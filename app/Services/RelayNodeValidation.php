<?php

namespace App\Services;

use App\Models\RelayNode;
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

    // Native clients use a single WebSocket route per DNS name, regardless of TCP port.
    public static function nativeWsDomain(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));

        return $host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false ? null : $host;
    }

    // Match the browser's authority and default path. Reject ambiguous numeric hosts
    // and dot segments instead of letting the URL parser redirect to another endpoint.
    public static function wssKey(string $url): ?string
    {
        if (strlen($url) > 2048 || ! preg_match('#\Awss://#i', $url)
            || preg_match('/[^\x21-\x7e]|[\\\\#<>"\x60{}]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) < 1) {
            return null;
        }
        try {
            $host = RelayAddress::host($parts['host']);
        } catch (InvalidArgumentException) {
            return null;
        }
        $ip = @inet_pton($host);
        if ($ip !== false && str_starts_with($ip, str_repeat("\0", 10)."\xff\xff")) {
            $ip = substr($ip, 12);
        }
        if (str_starts_with($host, '127.') || $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1'
            || ($ip !== false && strlen($ip) === 4 && (ord($ip[0]) === 127 || $ip === str_repeat("\0", 4)))
            || ($ip === false && preg_match('/(?:^|\.)(?:\d+|0x[a-f0-9]*)$/D', $host))) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        if (preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', $path)) {
            return null;
        }

        return RelayAddress::format($host, $parts['port'] ?? 443).$path
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** Check while holding the pool row lock, including during local adoption. */
    public static function wssTaken(string $key, RelayNode $node): bool
    {
        return RelayNode::whereNotNull('ws_url')->when($node->exists, fn ($q) => $q->whereKeyNot($node->id))
            ->pluck('ws_url')->contains(fn ($url) => self::wssKey($url) === $key);
    }

    public static function validUrl(string $url, string $scheme): bool
    {
        if ($scheme === 'wss') {
            return self::wssKey($url) !== null;
        }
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
