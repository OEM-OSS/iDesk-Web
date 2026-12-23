<?php

namespace App\Support;

class Asset
{
    /**
     * Candidate images share an API version. Key their assets by source revision
     * across replicas. Manual installs can omit the revision and use file times.
     */
    public static function version(string $path): string
    {
        if ($revision = config('idesk.build_sha')) {
            // Keep the raw source revision out of page markup.
            return 'web-'.substr(hash('sha256', 'idesk-assets:'.$revision), 0, 16);
        }

        return rawurlencode(config('idesk.build_version').'-'.(@filemtime(public_path($path)) ?: 'source'));
    }

    public static function url(string $path): string
    {
        return asset($path).'?v='.self::version($path);
    }
}
