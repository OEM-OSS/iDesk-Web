<?php

namespace App\Support;

/** Read both generations of installation settings before Laravel caches config. */
final class IDeskEnvironment
{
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
