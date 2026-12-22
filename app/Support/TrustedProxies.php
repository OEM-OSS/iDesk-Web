<?php

namespace App\Support;

use RuntimeException;

/** Shared by Laravel and the two WebSocket locations in the container. */
final class TrustedProxies
{
    /** @return list<string> */
    public static function addresses(?string $raw): array
    {
        $addresses = array_values(array_filter(
            array_map('trim', explode(',', $raw ?? '127.0.0.1,::1')),
            static fn (string $value) => $value !== '',
        ));
        if ($addresses === ['*']) {
            return $addresses;
        }

        foreach ($addresses as $address) {
            [$ip, $bits] = array_pad(explode('/', $address, 2), 2, null);
            $max = str_contains($ip, ':') ? 128 : 32;
            if (filter_var($ip, FILTER_VALIDATE_IP) === false
                || ($bits !== null && (! ctype_digit($bits) || (int) $bits > $max))) {
                throw new RuntimeException('TRUSTED_PROXIES must contain comma-separated IP addresses or CIDRs, or a single *.');
            }
        }

        return $addresses;
    }

    public static function nginx(?string $raw): string
    {
        $addresses = self::addresses($raw);
        // Laravel's explicit * trusts the immediate hop. Take only its
        // rightmost X-Forwarded-For value, never the entire forwarded chain.
        $any = $addresses === ['*'];
        $config = "real_ip_header X-Forwarded-For;\n";
        $config .= 'real_ip_recursive '.($any ? 'off' : 'on').";\n";
        foreach ($any ? ['0.0.0.0/0', '::/0'] : $addresses as $address) {
            $config .= "set_real_ip_from {$address};\n";
        }

        return $config;
    }
}
