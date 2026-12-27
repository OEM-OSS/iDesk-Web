<?php

namespace App\Support;

/** Read both generations of installation settings before Laravel caches config. */
final class IDeskEnvironment
{
    /** @return array{hbbs: bool, hbbr: bool} */
    public static function embeddedRoles(): array
    {
        $flag = static function (string $name, bool $default): bool {
            $raw = self::get($name, $default);
            $value = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($value === null) {
                throw new \RuntimeException('Expected a boolean value for IDESK_'.$name);
            }

            return $value;
        };

        // The image bundles both daemons by default. A standalone Laravel
        // installation manages external services unless configured otherwise.
        $both = $flag('EMBEDDED_SERVER', $flag('DOCKER', false));
        $hbbs = $flag('EMBEDDED_HBBS', $both);
        $hbbr = $flag('EMBEDDED_HBBR', $both);
        if ($hbbr && ! $hbbs) {
            throw new \RuntimeException('IDESK_EMBEDDED_HBBR requires IDESK_EMBEDDED_HBBS. Use the standalone relay image for a separate host.');
        }

        return compact('hbbs', 'hbbr');
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        $legacy = $name === 'SERVER_DIR' ? 'RUSTDESK_DIR' : $name;
        $new = env('IDESK_'.$name);
        $old = env('CORTENDESK_'.$legacy);
        if ($name === 'SERVER_DIR') {
            $new = is_string($new) ? rtrim($new, '/') : $new;
            $old = is_string($old) ? rtrim($old, '/') : $old;
        }
        if ($new !== null && $new !== '' && $old !== null && $old !== '' && $new !== $old
            && in_array($name, ['PUBLIC_KEY', 'SERVER_SECRET', 'SERVER_DIR', 'INSTALL_MODE'], true)) {
            throw new \RuntimeException('Conflicting old and new configuration for IDESK_'.$name);
        }

        if ($new !== null && $new !== '') {
            return $new;
        }

        return $old !== null && $old !== '' ? $old : $default;
    }
}
