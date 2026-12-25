<?php

namespace App\Support;

/** Normalize regional tags and saved preferences from earlier versions. */
final class ConsoleLocale
{
    public const NAMES = ['en' => 'English', 'zh' => '简体中文'];

    public static function fromTag(mixed $tag): ?string
    {
        if (! is_string($tag)) {
            return null;
        }

        $language = explode('-', str_replace('_', '-', strtolower(trim($tag))), 2)[0];

        return isset(self::NAMES[$language]) ? $language : null;
    }
}
