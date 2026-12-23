<?php

namespace App\Models;

use App\Support\DeviceUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable(['user_id', 'token', 'device_id', 'device_uuid', 'device_os', 'device_name', 'client_type', 'expires_at', 'last_used_at'])]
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

    public static function issue(User $user, array $deviceInfo = []): self
    {
        return static::create([
            'user_id' => $user->id,
            'token' => Str::random(48),
            'device_id' => $deviceInfo['id'] ?? null,
            'device_uuid' => $deviceInfo['uuid'] ?? null,
            'device_os' => $deviceInfo['os'] ?? null,
            'device_name' => $deviceInfo['name'] ?? null,
            'client_type' => $deviceInfo['type'] ?? null,
            'expires_at' => now()->addDays(self::LIFETIME_DAYS),
        ]);
    }

    public function isValid(): bool
    {
        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
