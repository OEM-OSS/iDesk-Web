<?php

namespace App\Support;

/** Shared by device throttling and the tokenless device endpoints. */
final class DeviceId
{
    public static function fromInput(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value)) {
            return '';
        }

        // Never truncate an identifier into another device's namespace.
        return mb_strlen((string) $value) <= 255 ? (string) $value : '';
    }
}
