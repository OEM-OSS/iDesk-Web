<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class RelayNodeValidation
{
    /** check_ws uses the client-visible ID endpoint, which can differ from the internal listener. */
    public static function idPort(?string $address = null): int
    {
        $address = trim($address ?? Setting::server('id_server'));
        if ($address === '') {
            $address = trim((string) config('idesk.id_server'));
        }
        if ($address === '') {
            return (int) config('idesk.hbbs_port', 21116);
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return 21116;
        }

        $port = parse_url(str_contains($address, '://') ? $address : 'tcp://'.$address, PHP_URL_PORT);

        return $port ?: 21116;
    }

    public static function conflictsWithId(int $port, ?string $address = null): bool
    {
        $idPort = self::idPort($address);

        return $port === $idPort || $port === $idPort - 1;
    }

    public static function validUrl(string $url, string $scheme): bool
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\#]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        try {
            RelayAddress::host($parts['host'] ?? '');
        } catch (InvalidArgumentException) {
            return false;
        }

        return ($parts['scheme'] ?? '') === $scheme
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ($parts['port'] ?? 443) > 0;
    }

    /** Validate transport-specific constraints after the form's type and range rules. */
    public static function normalize(array $data): array
    {
        foreach (['advertise_host', 'probe_host'] as $field) {
            if ($field === 'probe_host' && blank($data[$field] ?? null)) {
                $data[$field] = null;

                continue;
            }
            try {
                $data[$field] = RelayAddress::host($data[$field]);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['form.'.$field => __('relays.invalid_host')]);
            }
        }
        if (filled($data['ws_url'] ?? null) && ! self::validUrl($data['ws_url'], 'wss')) {
            throw ValidationException::withMessages(['form.ws_url' => __('relays.invalid_wss')]);
        }
        if ($data['native_ws_enabled']) {
            $port = (int) $data['advertise_port'];
            if (self::conflictsWithId($port)) {
                throw ValidationException::withMessages(['form.advertise_port' => __('relays.id_conflict')]);
            }
            if ($port > 65533 && filter_var($data['advertise_host'], FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages(['form.advertise_port' => __('relays.ws_port')]);
            }
        }
        foreach (['advertise_port', 'listen_port', 'probe_port', 'sort_order',
            'capacity_pairs', 'capacity_mbps', 'warn_pct', 'recover_pct'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        foreach (['native_enabled', 'native_ws_enabled', 'wss_probe_enabled'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (bool) $data[$field];
            }
        }
        if (isset($data['limits'])) {
            $data['limits'] = RelayLimits::normalize($data['limits']);
        }

        return $data;
    }
}
