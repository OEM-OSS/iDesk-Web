<?php

namespace App\Support;

class UpdateChecker
{
    public static function releaseNotesUrl(string $version): string
    {
        return '';
    }

    public static function enabled(): bool
    {
        return false;
    }

    public static function upgradeAvailable(): ?string
    {
        return null;
    }

    public static function latestVersion(): ?string
    {
        return null;
    }
}
