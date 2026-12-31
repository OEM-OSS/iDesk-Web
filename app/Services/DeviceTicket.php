<?php

namespace App\Services;

use App\Models\ClientToken;
use App\Models\Device;
use App\Support\DeviceUuid;
use Illuminate\Support\Facades\DB;

final class DeviceTicket
{
    public const TTL = 7 * 86400;

    private const RENEW_BEFORE = 2 * 86400;

    public static function forToken(ClientToken $token): array
    {
        if (! ServerLink::configured() || (string) $token->device_id === '' || ! $token->matchesDevice($token->device)) {
            return [];
        }

        return self::issue($token->device, $token->device_uuid);
    }

    /** @return array{device_ticket: string, device_ticket_exp: int}|array{} */
    public static function issue(Device $device, string $uuid, mixed $expires = null): array
    {
        $id = (string) $device->rustdesk_id;
        if (! ServerLink::configured() || $id === '' || strlen($id) > 253
            || ! $device->exists || $device->trashed() || $device->status !== Device::STATUS_ACTIVE
            || $device->credential_rev < 1 || $device->credential_rev > 4294967295
            || ! DeviceUuid::matches((string) $device->uuid, $uuid)) {
            return [];
        }

        $now = now()->getTimestamp();
        // The client's expiry is only a renewal hint, never a credential.
        if ((is_int($expires) || (is_string($expires) && ctype_digit($expires)))
            && (int) $expires >= $now + self::RENEW_BEFORE && (int) $expires <= $now + self::TTL) {
            return [];
        }

        // Native HTTP sends encode64(get_uuid()). RegisterPk sends the bytes,
        // including trailing NULs. Legacy devices may still send a plain UUID.
        $raw = base64_decode($uuid, true);
        if ($raw === false || base64_encode($raw) !== $uuid) {
            $raw = $uuid;
        }
        $expiration = $now + self::TTL;
        $payload = self::encode(json_encode([
            'v' => 1,
            'id' => $id,
            'u' => hash('sha256', $raw),
            'rev' => $device->credential_rev,
            'exp' => $expiration,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', "idesk-device-ticket-v1\0".$payload, ServerLink::secret(), true);
        $ticket = 'idt1.'.$payload.'.'.self::encode($signature);

        return strlen($ticket) <= 2048 ? ['device_ticket' => $ticket, 'device_ticket_exp' => $expiration] : [];
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function retainedRevision(string $id): int
    {
        return (int) DB::table('device_ticket_revocations')->where('rustdesk_id', $id)
            ->where('expires_at', '>=', now())->value('credential_rev');
    }

    public static function retire(string $id, int $revision): void
    {
        if ($id === '' || $revision <= 1) {
            return;
        }

        DB::table('device_ticket_revocations')->updateOrInsert(['rustdesk_id' => $id], [
            'credential_rev' => max($revision, self::retainedRevision($id)),
            'expires_at' => now()->addSeconds(self::TTL + 30),
        ]);
    }
}
