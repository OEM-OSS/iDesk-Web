<?php

namespace App\Services;

use InvalidArgumentException;

/** Mirror the server's relay_endpoint, including bracketed IPv6 and a trailing DNS dot. */
final class RelayAddress
{
    public static function host(string $value): string
    {
        $host = strtolower(preg_replace('/\.$/', '', trim($value)));
        if (str_starts_with($host, '[') && str_ends_with($host, ']') && str_contains($host, ':')) {
            $host = substr($host, 1, -1);
        }
        $bytes = @inet_pton($host);
        if ($bytes !== false && trim($bytes, "\0") !== '') {
            return inet_ntop($bytes);
        }
        if ($bytes !== false || strlen($host) > 253 || preg_match('/^[\d.]+$/D', $host)) {
            throw new InvalidArgumentException('Invalid relay host');
        }
        foreach (explode('.', $host) as $label) {
            if (! preg_match('/^(?!-)[a-z0-9_-]{1,63}(?<!-)$/D', $label)) {
                throw new InvalidArgumentException('Invalid relay host');
            }
        }

        return $host;
    }

    public static function format(string $host, int $port): string
    {
        return (str_contains($host, ':') ? "[$host]" : $host).':'.$port;
    }

    public static function parse(string $value, int $default = 21117): array
    {
        $value = trim($value);
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return [self::host($value), $default];
        }
        if (! preg_match('/^(\[[^]]+\]|[^:]+)(?::([0-9]{1,5}))?$/D', $value, $match)) {
            throw new InvalidArgumentException('Invalid relay endpoint');
        }
        $port = (int) ($match[2] ?? $default);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid relay port');
        }

        return [self::host($match[1]), $port];
    }
}
