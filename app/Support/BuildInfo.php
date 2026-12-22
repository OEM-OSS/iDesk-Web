<?php

namespace App\Support;

final class BuildInfo
{
    /** Only stable version numbers can be compared to published releases. */
    public static function comparable(): bool
    {
        return ! in_array(config('idesk.build_channel'), ['test', 'prerelease'], true)
            && preg_match('/^\d+\.\d+\.\d+$/D', (string) config('idesk.build_version')) === 1;
    }

    /** Numeric releases use v1.2.3. Candidate tags already include their channel. */
    public static function label(): string
    {
        $version = (string) config('idesk.build_version');

        return is_numeric(substr($version, 0, 1)) ? 'v'.$version : $version;
    }
}
