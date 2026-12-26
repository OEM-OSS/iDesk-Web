<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The .env file in the bundled server's data directory. hbbs and hbbr read it
 * at every start, and it takes precedence over the container environment.
 */
class ServerEnvFile
{
    public const NAME = '.env';

    /**
     * Rewrite the lines named in $names: set the ones in $values, drop the
     * rest, and keep any other line an operator put there.
     *
     * @param  list<string>  $names
     * @param  array<string, string>  $values
     */
    public static function write(array $names, array $values): void
    {
        $dir = (string) config('idesk.server_dir');
        $path = $dir.'/'.self::NAME;
        $lock = null;
        try {
            if ($dir === '' || ! is_dir($dir)) {
                throw new RuntimeException('Missing bundled server directory.');
            }

            // The entrypoint can create the lock as root. Linux flock also
            // works with a read-only descriptor in the web worker. Keep the
            // inode stable across renames of .env and across waiting writers.
            $lock = @fopen($path.'.lock', 'c') ?: @fopen($path.'.lock', 'rb');
            $deadline = hrtime(true) + 1_000_000_000;
            while (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
                if (! $lock || hrtime(true) >= $deadline) {
                    throw new RuntimeException('Cannot lock the bundled server environment.');
                }
                usleep(20_000);
            }

            clearstatcache(true, $path);
            self::replace($path, $names, $values);
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['serverEnvFile' => __('settings.server_env_write_failed')]);
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private static function replace(string $path, array $names, array $values): void
    {
        $kept = [];
        $sections = [];
        if (is_file($path)) {
            $current = file($path, FILE_IGNORE_NEW_LINES);
            if ($current === false) {
                throw new RuntimeException('Cannot read the bundled server environment.');
            }
            foreach ($current as $i => $line) {
                // hbbs/hbbr load only the unnamed INI section. Appending
                // below a header would silently disable the edit on restart.
                if (str_starts_with(ltrim($line), '[')) {
                    $sections = array_slice($current, $i);
                    break;
                }
                $name = strtoupper(trim(strtok($line, '=:') ?: ''));
                if (! in_array(str_replace('-', '_', $name), $names, true)) {
                    $kept[] = $line;
                }
            }
        }
        while ($kept !== [] && trim(end($kept)) === '') {
            array_pop($kept);
        }

        $lines = $kept;
        foreach ($values as $name => $value) {
            $lines[] = $name.'='.$value;
        }
        $lines = array_merge($lines, $sections);
        if ($lines === [] && ! is_file($path)) {
            return;
        }

        $bytes = $lines === [] ? '' : implode("\n", $lines)."\n";
        $temp = tempnam(dirname($path), '.env.');
        if ($temp === false) {
            throw new RuntimeException('Cannot create a temporary server environment.');
        }
        try {
            if (dirname($temp) !== realpath(dirname($path))
                || file_put_contents($temp, $bytes) !== strlen($bytes)
                || ! rename($temp, $path)) {
                throw new RuntimeException('Cannot replace the bundled server environment.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
