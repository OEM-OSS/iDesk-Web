<?php

namespace App\Support;

class Asset
{
    /**
     * Candidate images share an API version. Key their assets by source revision
     * across replicas. Manual installs use the deployed bytes.
     */
    public static function version(string $path): string
    {
        if ($revision = config('idesk.build_sha')) {
            // Keep the raw source revision out of page markup.
            return 'web-'.substr(hash('sha256', 'idesk-assets:'.$revision), 0, 16);
        }

        // One coherent version for the module, its worker and stylesheet.
        // A source checkout may not have generated the browser bundle yet.
        $bundle = ['rdclient/app.js', 'rdclient/session.worker.js', 'rdclient/app.css'];
        $files = in_array($path, $bundle, true) ? $bundle : [$path];
        $hash = hash_init('sha256');
        foreach ($files as $file) {
            $absolute = public_path($file);
            $digest = is_file($absolute) ? hash_file('sha256', $absolute) : 'missing';
            hash_update($hash, $file."\0".$digest."\0");
        }

        return 'web-'.substr(hash_final($hash), 0, 16);
    }

    public static function url(string $path): string
    {
        return asset($path).'?v='.self::version($path);
    }
}
