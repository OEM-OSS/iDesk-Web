<?php

namespace App\Models;

use App\Support\DeviceUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable(['user_id', 'token_hash', 'device_id', 'device_uuid', 'device_os', 'device_name', 'client_type', 'expires_at', 'last_used_at'])]
#[Hidden(['token', 'token_hash'])]
class ClientToken extends Model
{
    /** Client tokens live this long without use before expiring. */
    public const LIFETIME_DAYS = 30;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id', 'rustdesk_id');
    }

    /** The ID can be recycled, and MySQL may match a different spelling. */
    public function matchesDevice(?Device $device): bool
    {
        return $device !== null && ! $device->trashed()
            && $this->device_id === $device->rustdesk_id
            && DeviceUuid::matches((string) $device->uuid, (string) $this->device_uuid);
    }

    /** Account-only tokens have no device privileges. Reject partial bindings. */
    public function hasCurrentBinding(): bool
    {
        if ((string) $this->device_id === '') {
            return (string) $this->device_uuid === '';
        }

        return $this->matchesDevice($this->device);
    }

    /** @return array{0: self, 1: string} */
    public static function issue(User $user, array $deviceInfo = []): array
    {
        $plain = Str::random(48);
        $token = static::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'device_id' => $deviceInfo['id'] ?? null,
            'device_uuid' => $deviceInfo['uuid'] ?? null,
            'device_os' => $deviceInfo['os'] ?? null,
            'device_name' => $deviceInfo['name'] ?? null,
            'client_type' => $deviceInfo['type'] ?? null,
            'expires_at' => now()->addDays(self::LIFETIME_DAYS),
        ]);

        return [$token, $plain];
    }

    public static function findValid(string $bearer): ?self
    {
        if ($bearer === '') {
            return null;
        }

        $hash = hash('sha256', $bearer);
        $token = static::query()->where('token_hash', $hash)->first();

        return $token && hash_equals($token->token_hash, $hash) && $token->isValid() ? $token : null;
    }

    public function isValid(): bool
    {
        return strlen((string) $this->token_hash) === 64
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
