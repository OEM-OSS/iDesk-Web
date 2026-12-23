<?php

namespace App\Support;

use App\Models\Device;

/** UUIDs on the tokenless device endpoints, including legacy imports. */
final class DeviceUuid
{
    public static function fromInput(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255 ? $value : null;
    }

    /** Imported peers may hold the plain machine UUID or its base64 representation. */
    public static function matches(string $stored, string $sent): bool
    {
        if ($stored === '' || $sent === '') {
            return false;
        }

        if (hash_equals($stored, $sent)) {
            return true;
        }

        $decodedSent = base64_decode($sent, true);
        if ($decodedSent !== false && hash_equals($stored, rtrim($decodedSent, "\0"))) {
            return true;
        }

        $decodedStored = base64_decode($stored, true);

        return $decodedStored !== false && hash_equals(rtrim($decodedStored, "\0"), $sent);
    }

    /** Only sync may fill a missing binding or normalize an equivalent legacy UUID. */
    public static function bindForSync(Device $device, string $sent): bool
    {
        if ($sent === '' || $device->trashed()) {
            return false;
        }

        $stored = $device->uuid;
        if (hash_equals($stored, $sent)) {
            return true;
        }
        if ($stored !== '' && ! self::matches($stored, $sent)) {
            return false;
        }

        // Compare and set. A concurrent request may already have filled the
        // empty UUID. A lost race must not update inventory or run a heartbeat.
        $query = Device::query()->whereKey($device->getKey());
        if (in_array($device->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Default MySQL collations fold case, but base64 is case sensitive.
            $query->whereRaw('CAST(uuid AS BINARY) = ?', [$stored]);
        } else {
            $query->where('uuid', $stored);
        }
        if ($query->update(['uuid' => $sent]) !== 1) {
            return false;
        }

        // Later presence/inventory saves must never write the UUID again.
        $device->uuid = $sent;
        $device->syncOriginalAttribute('uuid');

        return true;
    }
}
