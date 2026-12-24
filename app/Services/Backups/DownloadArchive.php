<?php

namespace App\Services\Backups;

use App\Models\ClientDownload;
use App\Support\ClientPlatform;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PharData;
use RuntimeException;
use Throwable;

/** Installers belong to the console snapshot. Never overwrite an existing file. */
final class DownloadArchive
{
    private array $changes = [];

    private array $created = [];

    public int $missing = 0;

    /** @return array<int, ?string> SHA-256 by row ID, null for a missing unpublished build */
    public static function collect(iterable $rows, string $package): array
    {
        $digests = [];
        foreach ($rows as $row) {
            [$id, $name, $size, $hash] = self::metadata($row);
            $path = Storage::disk(ClientDownload::DISK)->path($name);
            if (! $row['is_published'] && ! file_exists($path) && ! is_link($path)) {
                // A placeholder left by a metadata-only legacy restore.
                $digests[$id] = null;
                continue;
            }
            $dir = $package.'/downloads';
            if (! is_dir($dir) && ! mkdir($dir, 0700)) {
                throw new RuntimeException('Could not create the installer backup directory.');
            }
            $copy = $dir.'/'.$id;
            if (is_link($path) || ! is_file($path) || filesize($path) !== $size
                || ! @copy($path, $copy) || filesize($copy) !== $size
                || ($digest = hash_file('sha256', $copy)) === false || ($hash !== null && $hash !== $digest)) {
                throw new RuntimeException("Could not verify client installer {$id} for backup.");
            }
            $digests[$id] = $digest;
        }

        return $digests;
    }

    public function prepare(PharData $archive, iterable $rows, ?array $digests): void
    {
        foreach ($rows as $row) {
            [$id, $name, $size, $hash] = self::metadata($row);
            if (isset($this->changes[$id]) || ($digests !== null && ! array_key_exists($id, $digests))) {
                throw new RuntimeException('The backup has an invalid installer index.');
            }
            $this->changes[$id] = [];
            $disk = Storage::disk(ClientDownload::DISK);
            $path = $disk->path($name);
            $digest = $digests[$id] ?? null;
            if ($digest === null) {
                // A legacy backup may be restored on top of its old download volume.
                // Only retain public links if the exact bytes can be verified.
                if ($digests !== null && $row['is_published']) {
                    throw new RuntimeException("The backup is missing published installer {$id}.");
                }
                if ($hash === null || ! self::matches($path, $size, $hash)) {
                    $this->changes[$id] = ['is_published' => false];
                    if (file_exists($path) || is_link($path)) {
                        // Editing/deleting the placeholder must not delete unrelated bytes.
                        $this->changes[$id]['filename'] = self::freshName($name);
                    }
                    $this->missing++;
                }
                continue;
            }

            $member = 'downloads/'.$id;
            if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)
                || ($hash !== null && $hash !== $digest) || ! isset($archive[$member])
                || ! $archive[$member]->isFile() || $archive[$member]->isLink()
                || $archive[$member]->getSize() !== $size) {
                throw new RuntimeException("The backup contains an invalid client installer {$id}.");
            }
            $source = $archive[$member]->getPathname();
            $this->changes[$id]['sha256'] = $digest;
            if (self::matches($path, $size, $digest)) {
                if (hash_file('sha256', $source) !== $digest) {
                    throw new RuntimeException("Client installer {$id} failed verification.");
                }
                continue;
            }

            // New files stay unreachable until the corresponding row commits.
            if (file_exists($path) || is_link($path) || DB::table('client_downloads')->where('filename', $name)->exists()) {
                $name = self::freshName($name);
                $this->changes[$id]['filename'] = $name;
                $path = $disk->path($name);
            }
            // A cached disk adapter may outlive the original downloads directory.
            $root = dirname($path);
            if (! is_dir($root) && ! @mkdir($root, 0755, true) && ! is_dir($root)) {
                throw new RuntimeException('Could not create the downloads directory.');
            }
            $target = @fopen($path, 'xb');
            if (! $target) {
                throw new RuntimeException("Could not stage client installer {$id}.");
            }
            $this->created[$name] = $path;
            try {
                $input = fopen($source, 'rb');
                try {
                    if (stream_copy_to_stream($input, $target) !== $size || ! fflush($target)) {
                        throw new RuntimeException("Incomplete client installer {$id}.");
                    }
                } finally {
                    fclose($input);
                }
            } finally {
                fclose($target);
            }
            clearstatcache(true, $path);
            if (! self::matches($path, $size, $digest) || ! @chmod($path, 0644)) {
                throw new RuntimeException("Client installer {$id} failed verification.");
            }
        }
    }

    public function restoredRow(array $row): array
    {
        return array_replace($row, $this->changes[$row['id']]);
    }

    public function discardIfUncommitted(): void
    {
        foreach ($this->created as $name => $path) {
            try {
                if (! DB::table('client_downloads')->useWritePdo()->where('filename', $name)->exists()) {
                    @unlink($path);
                }
            } catch (Throwable) {
                // Leave it alone if the outcome of COMMIT cannot be confirmed.
                return;
            }
        }
    }

    private static function freshName(string $name): string
    {
        return 'restored-'.bin2hex(random_bytes(16)).'.'.ClientPlatform::extension($name);
    }

    private static function matches(string $path, int $size, string $digest): bool
    {
        return ! is_link($path) && is_file($path) && filesize($path) === $size && hash_file('sha256', $path) === $digest;
    }

    private static function metadata(array $row): array
    {
        $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT);
        $size = filter_var($row['size'] ?? null, FILTER_VALIDATE_INT);
        $name = $row['filename'] ?? null;
        $hash = $row['sha256'] ?? null;
        if (! $id || $id < 1 || $size === false || $size < 0 || ! isset($row['is_published'])
            || ! is_string($name) || strlen($name) > 255 || ! preg_match('/\A[\pL\pN_-][\pL\pN_.-]*\z/u', $name)
            || ! ClientPlatform::extensionAllowed($name)
            || ($hash !== null && (! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)))) {
            throw new RuntimeException('Invalid client installer metadata.');
        }

        return [$id, $name, $size, $hash];
    }
}
