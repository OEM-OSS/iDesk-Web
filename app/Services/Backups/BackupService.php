<?php

namespace App\Services\Backups;

use App\Models\AddressBookEntry;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use App\Services\OidcService;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use App\Support\DatabaseSnapshot;
use Carbon\CarbonInterface;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use PharData;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Backups: one .tar or encrypted .tar.enc per backup holding the whole database as gzipped JSON
 * lines (one file per table), the settings that live in it, and the files
 * outside it that an install cannot be rebuilt without: the APP_KEY the
 * encrypted settings depend on, the server link secret, and the embedded ID
 * server's key pair and peer database.
 *
 * The dump is written by PHP, not mysqldump, so the same archive restores into
 * MySQL or MariaDB regardless of which produced it and the image needs no
 * client tools. Restore replaces every data table and re-keys encrypted values
 * when the archive came from a different APP_KEY, so an archive from one
 * install restores cleanly into a fresh one.
 *
 * Archive layout (format 1):
 *   manifest.json                  what is inside, versions, row counts
 *   db/<table>.ndjson.gz           one JSON object per row
 *   files/app_key                  config('app.key') at backup time
 *   files/server_secret            when the console-server link is on
 *   files/idesk-server/            embedded server keys and peer database
 *                                  from IDESK_SERVER_DIR
 *   downloads/<id>                 optional client installers, indexed by digest
 * Legacy format 1 archives store these three files under files/rustdesk/.
 */
class BackupService
{
    public const FORMAT = 1;

    private const APP = 'idesk';

    /** The archive's app marker determines its directory, regardless of its filename. */
    private const SERVER_DIRS = [self::APP => 'idesk-server', 'cortendesk' => 'rustdesk'];

    public const PREFIX = self::APP.'-backup-';

    /** A backup file name: our prefix, a timestamp, an optional tag. Also what the download route accepts. */
    public const NAME_PATTERN = '/\A(?:idesk|cortendesk)-backup-(\d{8}-\d{6})(?:-[a-z0-9]{1,16})?\.tar(?:\.enc)?\z/';

    /** Transient and installation-local state excluded from the archive and table replacement. */
    public const SKIP_TABLES = [
        'relay_node_credentials', 'client_tokens', 'device_share_sessions',
        'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs',
        'oidc_auth_requests', 'password_reset_tokens', 'password_resets', 'pending_server_restores',
    ];

    /** In the archive for the record; the live schema owns it on restore. */
    public const KEEP_ON_RESTORE = ['migrations'];

    /**
     * Laravel-encrypted columns. The archive must need only its own APP_KEY
     * even when the source installation has rotated keys several times.
     *
     * @var array<string, list<string>>
     */
    public const ENCRYPTED_COLUMNS = [
        'settings' => ['value'],
        'users' => ['totp_secret'],
        'address_books' => ['default_password_enc'],
        'address_book_entries' => ['password_enc'],
    ];

    public const SERVER_FILES = ['id_ed25519', 'id_ed25519.pub', 'db_v2.sqlite3'];

    /**
     * Retention tiers, all applied at once: the newest N backups, the first
     * backup of each of the last N weeks, the first of each of the last N
     * months. Defaults: a week of dailies, two months of weeklies, half a year
     * of monthlies. 0 turns a tier off; all three at 0 keeps everything.
     */
    public const DEFAULT_KEEP = ['daily' => 7, 'weekly' => 8, 'monthly' => 6];

    public const MAX_KEEP = 365;

    public const TARGETS = ['none' => 'None', 'ftp' => 'FTP / FTPS', 's3' => 'S3-compatible storage'];

    private const CHUNK = 500;

    // Count encoded JSON bytes, excluding the LF or CRLF terminator.
    private const MAX_ROW_BYTES = 32 * 1024 * 1024;

    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    // ---- settings ---------------------------------------------------------

    /**
     * @return array{enabled: bool, keep: array{daily: int, weekly: int, monthly: int}, target: string}
     */
    public static function settings(): array
    {
        $keep = [];
        foreach (self::DEFAULT_KEEP as $tier => $default) {
            $stored = Setting::get('backup_keep_'.$tier);
            $keep[$tier] = $stored === null || $stored === '' ? $default : max(0, min(self::MAX_KEEP, (int) $stored));
        }

        $target = (string) Setting::get('backup_target', 'none');

        return [
            'enabled' => Setting::get('backup_enabled', '1') === '1',
            'keep' => $keep,
            'target' => isset(self::TARGETS[$target]) ? $target : 'none',
        ];
    }

    /** The configured off-site target, or null when copies are off. */
    public static function target(): ?RemoteTarget
    {
        return match (self::settings()['target']) {
            'ftp' => new FtpTarget(
                host: (string) Setting::get('backup_ftp_host', ''),
                port: (int) Setting::get('backup_ftp_port', '21'),
                username: (string) Setting::get('backup_ftp_username', ''),
                password: self::secret('backup_ftp_password'),
                path: (string) Setting::get('backup_ftp_path', ''),
                tls: Setting::get('backup_ftp_tls', '0') === '1',
            ),
            's3' => new S3Target(
                bucket: (string) Setting::get('backup_s3_bucket', ''),
                region: (string) Setting::get('backup_s3_region', ''),
                accessKey: (string) Setting::get('backup_s3_access_key', ''),
                secretKey: self::secret('backup_s3_secret_key'),
                endpoint: (string) Setting::get('backup_s3_endpoint', ''),
                prefix: (string) Setting::get('backup_s3_prefix', ''),
                pathStyle: Setting::get('backup_s3_path_style', '0') === '1',
            ),
            default => null,
        };
    }

    public static function secret(string $key): string
    {
        $stored = (string) Setting::get($key, '');
        if ($stored === '') {
            return '';
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Whether the daily run is owed: nothing scheduled since midnight. Calendar
     * based, so a box that was off at 03:30 catches up the next time the
     * scheduler runs.
     */
    public static function due(?CarbonInterface $lastScheduled, ?CarbonInterface $now = null): bool
    {
        return $lastScheduled === null || $lastScheduled->lt(($now ?? now())->copy()->startOfDay());
    }

    /**
     * Which of these backups the retention tiers do not cover.
     *
     * Every backup is a daily point; the oldest backup inside a week or a
     * month is that period's weekly or monthly point. Periods are counted from
     * the newest backup, so a gap in the run does not silently widen what is
     * kept.
     *
     * @param  list<array{name: string, created_at: CarbonInterface}>  $entries
     * @param  array{daily: int, weekly: int, monthly: int}  $keep
     * @return list<string> names to delete, oldest first
     */
    public static function prunable(array $entries, array $keep): array
    {
        $keep = array_map(fn ($n) => max(0, (int) $n), $keep + self::DEFAULT_KEEP);
        if (array_sum($keep) <= 0) {
            return [];
        }

        usort($entries, fn ($a, $b) => $b['created_at'] <=> $a['created_at'] ?: strcmp($b['name'], $a['name']));

        $kept = [];
        foreach (array_slice($entries, 0, $keep['daily']) as $entry) {
            $kept[$entry['name']] = true;
        }

        foreach (['weekly' => 'o-W', 'monthly' => 'Y-m'] as $tier => $format) {
            if ($keep[$tier] === 0) {
                continue;
            }
            // Newest first, so the last write per period is the oldest backup
            // in it, and the keys arrive newest period first.
            $firstOfPeriod = [];
            foreach ($entries as $entry) {
                $firstOfPeriod[$entry['created_at']->format($format)] = $entry['name'];
            }
            foreach (array_slice($firstOfPeriod, 0, $keep[$tier], true) as $name) {
                $kept[$name] = true;
            }
        }

        $delete = [];
        foreach (array_reverse($entries) as $entry) {
            if (! isset($kept[$entry['name']])) {
                $delete[] = $entry['name'];
            }
        }

        return $delete;
    }

    /** The timestamp baked into one of our file names, or null for anything else. */
    public static function createdAtFromName(string $name): ?Carbon
    {
        if (! preg_match(self::NAME_PATTERN, $name, $m)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Ymd-His', $m[1]) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    // ---- storage ----------------------------------------------------------

    public function directory(): string
    {
        $dir = rtrim((string) config('idesk.backups_path'), '/');
        if ($dir === '') {
            throw new RuntimeException('No backup directory is configured (IDESK_BACKUPS_PATH).');
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create the backup directory {$dir}.");
        }
        if (! is_writable($dir)) {
            throw new RuntimeException("The backup directory {$dir} is not writable.");
        }

        return $dir;
    }

    /**
     * Local backups, newest first.
     *
     * @return list<array{name: string, path: string, size: int, created_at: Carbon, manifest: ?array}>
     */
    public function list(): array
    {
        $dir = $this->directory();
        $rows = [];

        // A directory name can contain glob metacharacters. A failed scan
        // must never be mistaken for a successful scan of an empty directory.
        $names = @scandir($dir, SCANDIR_SORT_NONE);
        if ($names === false) {
            throw new RuntimeException("Cannot list the backup directory {$dir}.");
        }
        foreach ($names as $name) {
            if (! preg_match(self::NAME_PATTERN, $name)) {
                continue;
            }
            $path = $dir.'/'.$name;
            if (is_link($path) || ! is_file($path) || ($size = @filesize($path)) === false) {
                throw new RuntimeException("Cannot inspect backup {$name}.");
            }

            // A sidecar another user wrote (artisan run as root) is skipped,
            // not fatal. Use the embedded timestamp when the sidecar is missing.
            $manifest = null;
            if (! is_link($path.'.json') && is_readable($path.'.json')) {
                $decoded = json_decode((string) @file_get_contents($path.'.json'), true);
                $manifest = is_array($decoded) ? $decoded : null;
            }

            $created = null;
            if (is_string($manifest['created_at'] ?? null)) {
                try {
                    $created = Carbon::parse($manifest['created_at']);
                } catch (Throwable) {
                    $created = null;
                }
            }

            $rows[] = [
                'name' => $name,
                'path' => $path,
                'size' => $size,
                'created_at' => $created ?? self::createdAtFromName($name) ?? Carbon::createFromTimestamp((int) filemtime($path)),
                'manifest' => $manifest,
            ];
        }

        // Sort across both prefixes, including archives copied from an older host.
        usort($rows, fn ($a, $b) => $b['created_at'] <=> $a['created_at'] ?: strcmp($b['name'], $a['name']));

        return $rows;
    }

    /** Absolute path of a named local backup, or null when there is no such file. */
    public function path(string $name): ?string
    {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            return null;
        }
        $path = $this->directory().'/'.$name;

        return ! is_link($path) && is_file($path) ? $path : null;
    }

    public function delete(string $name, ?RemoteTarget $target = null): void
    {
        $path = $this->path($name);
        if ($path === null) {
            throw new RuntimeException("No backup named {$name}.");
        }
        $size = @filesize($path);
        if ($target !== null && $size === false) {
            throw new RuntimeException("Cannot inspect backup {$name}.");
        }
        if (! @unlink($path)) {
            throw new RuntimeException("Could not delete {$name}.");
        }
        @unlink($path.'.json');

        // Keep retry state with the source archives, outside the console
        // database and its dumps. A restored console or a new empty mount
        // must never inherit authority to prune another directory's history.
        if ($target !== null) {
            @unlink($this->markerPrefix($target, 'upload').$name);
            if (! $this->writeMarker($this->markerPrefix($target, 'delete').$name, (string) $size)) {
                throw new RuntimeException("Deleted {$name} locally but could not queue its off-site removal.");
            }
        }
    }

    private function writeMarker(string $marker, string $value): bool
    {
        $tmp = $marker.'.'.bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $value) !== strlen($value) || ! @rename($tmp, $marker)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private function markerPrefix(RemoteTarget $target, string $action): string
    {
        $dir = $this->directory();
        // S3 endpoints and FTP home directories may differ even when the
        // UI labels match. Keep the original RemoteTarget contract usable.
        $location = $target instanceof S3Target || $target instanceof FtpTarget ? $target->location() : $target->label();
        $scope = [$dir, $target::class, $location];
        $id = hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR), (string) config('app.key'));

        return $dir.'/.idesk-'.$action.'-'.$id.'-';
    }

    /** Lock before unlinking locally. A remote error leaves the retry marker in place. */
    public function deleteManually(string $name, ?RemoteTarget $target): ?string
    {
        return $this->withCopyLock(function () use ($name, $target): ?string {
            $this->delete($name, $target);
            if ($target !== null) {
                try {
                    $this->removeManualCopy($target, $name);
                } catch (Throwable) {
                    return 'delete_pending';
                }
            }

            return null;
        });
    }

    /** Retry a previously queued manual deletion. */
    public function deleteRemote(RemoteTarget $target, string $name): void
    {
        $this->withCopyLock(fn () => $this->removeManualCopy($target, $name));
    }

    private function removeManualCopy(RemoteTarget $target, string $name): void
    {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            throw new RuntimeException('Invalid backup name.');
        }
        $remote = $target->list();
        $removed = $this->removeQueuedCopy($target, $name, $remote, $this->markerPrefix($target, 'delete').$name, manual: true);
        if (! $removed && array_key_exists($name, $remote)) {
            throw new RuntimeException("Could not confirm removal of the off-site copy of {$name}.");
        }
    }

    /** @param  array<string, int|null>  $remote */
    private function removeQueuedCopy(RemoteTarget $target, string $name, array $remote, string $marker, bool $manual = false): bool
    {
        clearstatcache();
        $path = dirname($marker).'/'.$name;
        if (file_exists($path) || is_link($path) || ! is_file($marker) || is_link($marker)) {
            return false;
        }
        $size = @file_get_contents($marker);
        if ($size === false || ! ctype_digit($size) || (isset($remote[$name]) && (string) $remote[$name] !== $size)) {
            throw new RuntimeException("Cannot verify the off-site copy of {$name}. Check the archive before removing it.");
        }
        $present = array_key_exists($name, $remote);
        if ($present) {
            // An explicit operator action applies only now. A scheduled retry
            // must recheck the size, even if the original removal was manual.
            if ($remote[$name] === null && ! $manual) {
                throw new RemoteSizeUnknown("Kept {$name}: the destination did not report its size. Automatic removal will retry.");
            }
            $target->delete($name);
        }
        @unlink($marker);

        return $present;
    }

    /**
     * Apply the retention tiers to the local backups.
     *
     * @param  array{daily: int, weekly: int, monthly: int}  $keep
     * @return list<string> names deleted
     */
    public function applyRetention(array $keep, ?RemoteTarget $target = null, ?string $created = null): array
    {
        return $this->withCopyLock(function () use ($keep, $target, $created): array {
            $deleted = self::prunable($this->checkedList($created), $keep);
            foreach ($deleted as $name) {
                $this->delete($name, $target);
            }

            return $deleted;
        });
    }

    private function checkedList(?string $created): array
    {
        $entries = $this->list();
        if ($created !== null && ! in_array($created, array_column($entries, 'name'), true)) {
            throw new RuntimeException("New backup {$created} is missing from the local listing. Check the backup directory.");
        }

        return $entries;
    }

    /**
     * Upload missing copies and retry specific local deletions. Archives
     * seen only on the target may belong to an older installation.
     *
     * @return array{uploaded: list<string>, deleted: list<string>}
     */
    public function syncRemote(RemoteTarget $target, ?string $created = null): array
    {
        return $this->withCopyLock(fn () => $this->mirror($target, $created));
    }

    private function withCopyLock(callable $operation): mixed
    {
        // Serialize uploads and deletions. A list taken before an upload
        // finishes cannot establish that the remote copy is absent.
        // flock rather than a cache lock: the kernel lets go when a run dies,
        // so a killed run cannot hold it.
        // Keep the same locks as the previous release during an upgrade.
        $handle = false;
        foreach ([storage_path('framework/backup-copy.lock'), sys_get_temp_dir().'/cortendesk-backup-copy.lock'] as $path) {
            if ($handle = @fopen($path, 'c') ?: @fopen($path, 'r')) {
                break;
            }
        }
        if ($handle === false) {
            throw new RuntimeException(__('messages.backup_copy_lock_failed'));
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException(__('messages.backup_copy_busy'));
        }

        try {
            return $operation();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{uploaded: list<string>, deleted: list<string>} */
    private function mirror(RemoteTarget $target, ?string $created): array
    {
        $local = [];
        foreach ($this->checkedList($created) as $row) {
            $local[$row['name']] = ['path' => $row['path'], 'size' => $row['size']];
        }

        $remote = [];
        foreach ($target->list() as $name => $size) {
            if (preg_match(self::NAME_PATTERN, $name)) {
                $remote[$name] = $size;
            }
        }

        $result = ['uploaded' => [], 'deleted' => []];

        $uploads = $this->markerPrefix($target, 'upload');
        $prefix = $this->markerPrefix($target, 'delete');
        $conflicts = [];
        foreach (array_reverse($local, true) as $name => $entry) {
            $path = $entry['path'];
            $marker = $uploads.$name;
            $present = array_key_exists($name, $remote);
            clearstatcache(true, $path);
            $size = @filesize($path);
            if ($size === false || is_link($path) || ! is_file($path)) {
                // A manual deletion may have finished while listing the target.
                // Defer that exact removal until a fresh local and remote scan.
                $removal = $prefix.$name;
                if ($name !== $created && ! file_exists($path) && ! is_link($path)
                    && is_file($removal) && ! is_link($removal)
                    && @file_get_contents($removal) === (string) $entry['size']) {
                    continue;
                }
                throw new RuntimeException("Cannot inspect backup {$name}.");
            }
            // Keep historical plaintext for local recovery without copying it off site.
            if (config('idesk.backup_require_encryption') && ! str_ends_with($name, '.tar.enc')) {
                continue;
            }
            if ($present && $remote[$name] === null) {
                continue;
            }
            if ($present && $remote[$name] === $size) {
                @unlink($marker);

                continue;
            }
            // Size alone cannot tell a failed transfer from a damaged local
            // archive or a name collision after switching backup locations.
            $digest = $target instanceof S3Target ? hash_file('sha256', $path) : null;
            if ($digest === false) {
                throw new RuntimeException("Cannot read backup {$name}.");
            }
            if ($present && ($digest === null || $remote[$name] > $size || is_link($marker) || ! is_file($marker)
                || @file_get_contents($marker) !== $digest)) {
                $conflicts[] = $name;

                continue;
            }
            if ($present) {
                try {
                    $this->readManifest($path);
                } catch (RuntimeException) {
                    $conflicts[] = $name;

                    continue;
                }
            }
            if (! $present && $digest !== null && ! $this->writeMarker($marker, $digest)) {
                throw new RuntimeException("Cannot record the off-site transfer of {$name}.");
            }
            try {
                $target->put($path, $name, $remote[$name] ?? null);
            } catch (RemoteConflict) {
                @unlink($marker);
                $conflicts[] = $name;

                continue;
            }
            @unlink($marker);
            $result['uploaded'][] = $name;
        }
        if ($conflicts !== []) {
            // Still send newer backups. Suspend all removals until checked.
            throw new RemoteConflict('Off-site conflict: kept the existing copy of '.$conflicts[0].'. Verify both archives before retrying.');
        }

        // Never infer a deletion from a missing file, even if this scan
        // found the new backup. A partial listing can still look healthy.
        $base = basename($prefix);
        $files = @scandir(dirname($prefix), SCANDIR_SORT_NONE);
        if ($files === false) {
            throw new RuntimeException('Cannot list queued off-site deletions.');
        }
        $unknown = null;
        foreach ($files as $file) {
            if (! str_starts_with($file, $base)) {
                continue;
            }
            $name = substr($file, strlen($base));
            if (! preg_match(self::NAME_PATTERN, $name)) {
                continue;
            }
            if (isset($local[$name])) {
                // A manual removal may have raced the directory scan.
                // Only cancel a retry if the archive is actually back.
                $path = $local[$name]['path'];
                clearstatcache(true, $path);
                if (is_file($path) && ! is_link($path)) {
                    @unlink($prefix.$name);
                }
                continue;
            }
            try {
                if ($this->removeQueuedCopy($target, $name, $remote, $prefix.$name)) {
                    $result['deleted'][] = $name;
                }
            } catch (RemoteSizeUnknown $e) {
                // Leave this marker for retry without blocking verified copies.
                $unknown ??= $e;
            }
        }
        if ($unknown !== null) {
            throw $unknown;
        }

        return $result;
    }

    /**
     * Bring a file an operator uploaded into the backup directory under a name
     * the rest of this class accepts, and verify it is one of ours.
     *
     * @return string the stored name
     */
    public function import(string $sourcePath, string $originalName, #[SensitiveParameter] ?string $passphrase = null): string
    {
        $manifest = $this->readManifest($sourcePath, $passphrase);
        $suffix = ($manifest['encrypted'] ?? false) ? '.tar.enc' : '.tar';

        $name = preg_match(self::NAME_PATTERN, $originalName) && str_ends_with($originalName, $suffix) ? $originalName : null;
        $dir = $this->directory();
        if ($name === null || is_file($dir.'/'.$name)) {
            $base = self::PREFIX.now()->format('Ymd-His').'-upload';
            $name = $base.$suffix;
            for ($i = 2; is_file($dir.'/'.$name); $i++) {
                $name = $base.$i.$suffix;
            }
        }

        $path = $dir.'/'.$name;
        $target = @fopen($path, 'xb');
        if (! $target) {
            throw new RuntimeException('Could not store the uploaded backup.');
        }
        try {
            try {
                @chmod($path, 0600);
                $input = fopen($sourcePath, 'rb');
                try {
                    if (stream_copy_to_stream($input, $target) !== filesize($sourcePath) || ! fflush($target)) {
                        throw new RuntimeException('Could not store the uploaded backup.');
                    }
                } finally {
                    fclose($input);
                }
            } finally {
                fclose($target);
            }
            $this->writeSummary($path, $manifest);
        } catch (Throwable $e) {
            @unlink($path.'.json');
            @unlink($path);
            throw $e;
        }

        return $name;
    }

    private function writeSummary(string $path, array $manifest): void
    {
        if (str_ends_with($path, '.enc')) {
            $created = $manifest['created_at'] ?? null;
            $manifest = [
                'format' => BackupCipher::FORMAT,
                'encrypted' => true,
                'created_at' => is_string($created) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)\z/', $created)
                    ? $created : self::createdAtFromName(basename($path))?->toIso8601String(),
                'trigger' => in_array($manifest['trigger'] ?? null, ['scheduled', 'manual'], true) ? $manifest['trigger'] : 'unknown',
                'tables' => count($manifest['tables']),
                'rows' => array_sum($manifest['tables']),
            ];
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (is_link($path.'.json') || file_put_contents($path.'.json', $json) !== strlen($json)) {
            throw new RuntimeException('Could not store the backup manifest.');
        }
        @chmod($path.'.json', 0600);
    }

    // ---- create -----------------------------------------------------------

    /**
     * @return array{name: string, path: string, size: int, manifest: array}
     */
    public function create(string $trigger = 'manual'): array
    {
        return $this->withLock(fn () => $this->createArchive($trigger));
    }

    private function createArchive(string $trigger): array
    {
        $dir = $this->directory();
        $key = BackupCipher::configuredKey();
        if ($key === null && config('idesk.backup_require_encryption')) {
            throw new RuntimeException('A backup key is required.');
        }
        $work = $this->workspace('work');

        try {
            // Before the restart a new dump would mix restored rows with the old server.
            ServerRestore::ensureNonePending();
            $pkg = $work.'/pkg';
            if (! mkdir($pkg.'/db', 0700, true) || ! mkdir($pkg.'/files/'.self::SERVER_DIRS[self::APP], 0700, true)) {
                throw new RuntimeException("Cannot write to {$dir}.");
            }

            $tables = $this->dumpDatabase($pkg.'/db');
            $files = $this->collectFiles($pkg.'/files');
            // Follow the snapshot, never a second live query or a directory listing.
            $downloads = isset($tables['client_downloads'])
                ? DownloadArchive::collect($this->readRows($pkg.'/db/client_downloads.ndjson.gz'), $pkg)
                : [];
            if (count($downloads) !== ($tables['client_downloads'] ?? 0)) {
                throw new RuntimeException('Incomplete client installer snapshot.');
            }

            $manifest = [
                'format' => self::FORMAT,
                'app' => self::APP,
                'app_version' => (string) config('idesk.build_version'),
                'created_at' => now()->toIso8601String(),
                'trigger' => $trigger,
                'app_url' => (string) config('app.url'),
                'db_driver' => DB::connection()->getDriverName(),
                'tables' => $tables,
                'files' => $files,
                'downloads' => $downloads,
            ];
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($pkg.'/manifest.json', $json) !== strlen($json)) {
                throw new RuntimeException('Could not write the backup manifest.');
            }

            $suffix = $key === null ? '.tar' : '.tar.enc';
            $name = self::PREFIX.now()->format('Ymd-His').$suffix;
            $path = $dir.'/'.$name;
            for ($i = 2; is_file($path); $i++) {
                $name = self::PREFIX.now()->format('Ymd-His')."-{$i}".$suffix;
                $path = $dir.'/'.$name;
            }

            // Built beside the package and moved into place in one step, so
            // the listing never shows a half-written archive.
            $tar = $this->openTar($work.'/archive.tar');
            $tar->buildFromDirectory($pkg);
            foreach ($downloads as $id => $digest) {
                if ($digest !== null && ! isset($tar['downloads/'.$id])) {
                    throw new RuntimeException("Could not archive client installer {$id}.");
                }
            }
            unset($tar);

            $archive = $work.'/archive.tar';
            if ($key !== null) {
                BackupCipher::encrypt($archive, $archive.'.enc', $key);
                $archive .= '.enc';
                $manifest['format'] = BackupCipher::FORMAT;
                $manifest['encrypted'] = true;
            }
            if (! chmod($archive, 0600) || ! rename($archive, $path)) {
                throw new RuntimeException("Could not write {$path}.");
            }
            $this->writeSummary($path, $manifest);

            return ['name' => $name, 'path' => $path, 'size' => (int) filesize($path), 'manifest' => $manifest];
        } finally {
            $this->removeTree($work);
        }
    }

    /**
     * Data tables of the live database, sorted. Excludes the transient ones.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $connection = DB::connection();
        $schema = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? $connection->getDatabaseName() : null;

        $names = $connection->getSchemaBuilder()->getTableListing(schema: $schema, schemaQualified: false);
        $names = array_filter($names, fn ($n) => ! in_array($n, self::SKIP_TABLES, true) && ! str_starts_with($n, 'sqlite_'));
        sort($names);

        return array_values($names);
    }

    /** All table reads, including paginated ones, must share one snapshot. */
    private function dumpDatabase(string $dir): array
    {
        return DatabaseSnapshot::read(function ($db) use ($dir) {
            $schema = $db->getSchemaBuilder();
            $tables = [];
            foreach ($this->tables() as $table) {
                $query = $db->table($table);
                if ($table === 'settings') {
                    $query->whereNotIn('key', [Setting::INSTALLATION_ID, 'relay_runtime_epoch']);
                }
                if ($table === 'invitations') {
                    $query->whereNotNull('accepted_at');
                }
                $rows = $schema->hasColumn($table, 'id')
                    ? $query->orderBy('id')->lazyById(1000)
                    : $query->cursor();
                $tables[$table] = $this->writeRows($table, $rows, "{$dir}/{$table}.ndjson.gz", Crypt::getFacadeRoot());
            }

            return $tables;
        });
    }

    /** Stream rows under the current key. Never export the historical keys. */
    private function writeRows(string $table, iterable $rows, string $file, Encrypter $source): int
    {
        $gz = gzopen($file, 'wb6');
        if ($gz === false) {
            throw new RuntimeException("Cannot write {$file}.");
        }
        $count = 0;
        try {
            foreach ($rows as $row) {
                $row = (array) $row;
                foreach (self::ENCRYPTED_COLUMNS[$table] ?? [] as $column) {
                    if (isset($row[$column])) {
                        $row[$column] = $this->rekey($source, $row[$column]);
                    }
                }
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                self::checkRowSize(strlen($line), $file);
                $line .= "\n";
                if (gzwrite($gz, $line) !== strlen($line)) {
                    throw new RuntimeException("Incomplete backup of {$table}.");
                }
                unset($line);
                $count++;
            }
        } finally {
            $closed = gzclose($gz);
        }
        if (! $closed) {
            throw new RuntimeException("Could not finish backup of {$table}.");
        }

        return $count;
    }

    /**
     * @return list<string> archive-relative names of what was collected
     */
    private function collectFiles(string $dir): array
    {
        $files = [];

        $key = (string) config('app.key');
        if ($key === '' || file_put_contents($dir.'/app_key', $key) !== strlen($key)) {
            throw new RuntimeException('Could not save the application key in the backup.');
        }
        $files[] = 'app_key';

        $secret = (string) config('idesk.server_secret');
        if ($secret !== '') {
            file_put_contents($dir.'/server_secret', $secret);
            $files[] = 'server_secret';
        }

        $server = (string) config('idesk.server_dir');
        if ($server === '' && ! config('idesk.embedded_server')) {
            return $files;
        }
        if ($server === '' || ! is_dir($server)) {
            throw new RuntimeException('The server directory is unavailable for backup.');
        }
        $prefix = self::SERVER_DIRS[self::APP].'/';
        foreach (self::SERVER_FILES as $name) {
            $source = $server.'/'.$name;
            if ($name === 'id_ed25519.pub' && ! file_exists($source)) {
                continue; // Derived from the private key on restore.
            }
            if (! is_file($source) || ! is_readable($source)) {
                throw new RuntimeException("Cannot read server file {$name} for backup.");
            }
            $relative = $prefix.$name;
            if ($name === 'db_v2.sqlite3') {
                $this->snapshotSqlite($source, $dir.'/'.$relative);
            } elseif (! copy($source, $dir.'/'.$relative)) {
                throw new RuntimeException("Cannot copy server file {$name} for backup.");
            }
            $files[] = $relative;
        }
        $public = ServerRestore::validateIdentity($dir.'/'.$prefix.'id_ed25519');
        $pubFile = $dir.'/'.$prefix.'id_ed25519.pub';
        if (is_file($pubFile) && trim((string) file_get_contents($pubFile)) !== $public) {
            throw new RuntimeException('The backup server keys do not match.');
        }

        return $files;
    }

    // Never fall back to a live file copy. Committed rows may still be in the WAL.
    private function snapshotSqlite(string $source, string $dest): void
    {
        try {
            $pdo = new PDO('sqlite:'.$source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            $pdo->exec('VACUUM INTO '.$pdo->quote($dest));
            unset($pdo);
            ServerRestore::validatePeers($dest);
        } catch (Throwable) {
            throw new RuntimeException('Could not create a consistent server peer database snapshot.');
        }
    }

    // ---- restore ----------------------------------------------------------

    /**
     * Read the manifest out of an archive without extracting the rest.
     *
     * @return array<string, mixed>
     */
    public function readManifest(string $path, #[SensitiveParameter] ?string $passphrase = null): array
    {
        return $this->withArchive($path, $passphrase, function (string $tar, bool $encrypted) {
            $manifest = $this->readPlainManifest($tar);
            unset($manifest['encrypted']);
            if ($encrypted) {
                $manifest['format'] = BackupCipher::FORMAT;
                $manifest['encrypted'] = true;
            }

            return $manifest;
        });
    }

    /** Validate every table without invoking restore, locks, staging or database writes. */
    public function verify(string $path, #[SensitiveParameter] ?string $passphrase = null): array
    {
        return $this->withArchive($path, $passphrase, function (string $plain) {
            $manifest = $this->readPlainManifest($plain);
            $archive = $this->openTar($plain);
            $work = $this->workspace('verify');
            try {
                foreach ($manifest['tables'] as $table => $expected) {
                    $member = "db/{$table}.ndjson.gz";
                    if (! $archive[$member]->isFile() || $archive[$member]->isLink()
                        || ! $archive->extractTo($work, [$member])) {
                        throw new RuntimeException('Invalid backup table.');
                    }
                    $file = $work.'/'.$member;
                    if (! is_file($file) || is_link($file) || iterator_count($this->readRows($file)) !== $expected) {
                        throw new RuntimeException('The row count does not match the backup manifest.');
                    }
                    unlink($file);
                }

                return ['tables' => count($manifest['tables']), 'rows' => array_sum($manifest['tables'])];
            } finally {
                $this->removeTree($work);
            }
        });
    }

    private function withArchive(string $path, #[SensitiveParameter] ?string $passphrase, callable $operation): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Backup is unavailable.');
        }
        if (! BackupCipher::encrypted($path)) {
            if (str_ends_with($path, '.tar.enc')) {
                throw new RuntimeException('Invalid encrypted backup header.');
            }

            return $operation($path, false);
        }

        $work = $this->workspace('decrypt');
        try {
            $plain = $work.'/archive.tar';
            BackupCipher::decrypt($path, $plain, BackupCipher::requireKey($passphrase));

            return $operation($plain, true);
        } finally {
            $this->removeTree($work);
        }
    }

    private function readPlainManifest(string $path): array
    {
        try {
            $tar = $this->openTar($path);
            if (! isset($tar['manifest.json'])) {
                throw new RuntimeException('no manifest');
            }
            $manifest = json_decode((string) $tar['manifest.json']->getContent(), true);
        } catch (Throwable) {
            throw new RuntimeException('That file is not a supported iDesk backup.');
        }

        if (! is_array($manifest) || ! is_string($manifest['app'] ?? null) || ! isset(self::SERVER_DIRS[$manifest['app']])) {
            throw new RuntimeException('That file is not a supported iDesk backup.');
        }
        if (($manifest['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('That backup was written in a format this version cannot read. Upgrade iDesk first.');
        }
        // Format 1 has always contained these entries. Reject partial uploads
        // before restore can replace the live database with an empty one.
        if (! is_array($manifest['tables'] ?? null)
            || ! isset($manifest['tables']['settings'], $manifest['tables']['users'], $tar['files/app_key'])) {
            throw new RuntimeException('The backup is missing required data.');
        }
        foreach ($manifest['tables'] as $table => $count) {
            if (! is_string($table) || ! preg_match('/\A[a-zA-Z0-9_]+\z/', $table) || ! is_int($count) || $count < 0 || ! isset($tar["db/{$table}.ndjson.gz"])) {
                throw new RuntimeException('The backup has an invalid or missing table.');
            }
        }
        $serverDir = self::SERVER_DIRS[$manifest['app']];
        $allowed = ['app_key', 'server_secret'];
        foreach (self::SERVER_FILES as $name) {
            $allowed[] = $serverDir.'/'.$name;
        }
        if (! is_array($manifest['files'] ?? null) || ! in_array('app_key', $manifest['files'], true)) {
            throw new RuntimeException('The backup is missing its file list.');
        }
        foreach ($manifest['files'] as $file) {
            if (! in_array($file, $allowed, true) || ! isset($tar['files/'.$file])) {
                throw new RuntimeException('The backup has an invalid or missing file.');
            }
        }
        if (array_key_exists('downloads', $manifest)
            && (! is_array($manifest['downloads']) || count($manifest['downloads']) !== ($manifest['tables']['client_downloads'] ?? 0))) {
            throw new RuntimeException('The backup has an incomplete installer list.');
        }

        return $manifest;
    }

    /**
     * Replace every data table, and stage the server files, from an archive.
     *
     * @return array{
     *   tables: int, rows: int, rekeyed: bool, files: list<string>,
     *   restart_needed: bool, dropped_columns: array<string, list<string>>,
     *   app_version: string, missing_downloads: int, active_api_tokens: int
     * }
     */
    public function restore(string $path, #[SensitiveParameter] ?string $passphrase = null): array
    {
        return $this->withLock(fn () => $this->withArchive($path, $passphrase, $this->restoreArchive(...)));
    }

    private function restoreArchive(string $path): array
    {
        $staged = null;
        $downloads = new DownloadArchive;
        $work = $this->workspace('restore');

        try {
            ServerRestore::ensureNonePending();
            $manifest = $this->readPlainManifest($path);

            $live = $this->tables();
            $archived = array_keys($manifest['tables']);
            $restore = array_values(array_filter(
                $archived,
                fn ($t) => ! in_array($t, self::KEEP_ON_RESTORE, true) && ! in_array($t, self::SKIP_TABLES, true),
            ));

            $unknown = array_diff($restore, $live);
            if ($unknown !== []) {
                throw new RuntimeException(
                    'The backup was made with version '.($manifest['app_version'] ?? '?')
                    .' and contains tables this install does not have ('.implode(', ', $unknown).'). Upgrade first, then restore.'
                );
            }

            // Use only known tables and the server paths for this archive format.
            // The active link secret remains under the control of the installation.
            $serverPath = 'files/'.self::SERVER_DIRS[$manifest['app']];
            $members = [];
            foreach ($restore as $table) {
                $members[] = "db/{$table}.ndjson.gz";
            }
            foreach ($manifest['files'] as $file) {
                if ($file !== 'server_secret') {
                    $members[] = 'files/'.$file;
                }
            }
            $archive = $this->openTar($path);
            foreach ($members as $member) {
                if (! $archive[$member]->isFile() || $archive[$member]->isLink()) {
                    throw new RuntimeException('The backup contains an invalid file type.');
                }
            }
            if (! $archive->extractTo($work, $members)) {
                throw new RuntimeException('Could not extract the backup.');
            }
            foreach ($members as $member) {
                if (! is_file($work.'/'.$member) || is_link($work.'/'.$member) || ! is_readable($work.'/'.$member)) {
                    throw new RuntimeException('The backup contains an unreadable or invalid file.');
                }
            }
            $oldKey = trim((string) file_get_contents($work.'/files/app_key'));
            if ($oldKey === '') {
                throw new RuntimeException('The backup has no application key.');
            }
            $source = new Encrypter($this->keyBytes($oldKey), (string) config('app.cipher'));
            // Older archives may contain values from before a rotation.
            // Accept only extra keys explicitly provided by the operator.
            $source->previousKeys(array_map($this->keyBytes(...), config('app.previous_keys', [])));

            $result = ['tables' => 0, 'rows' => 0, 'rekeyed' => $oldKey !== (string) config('app.key'), 'files' => [], 'restart_needed' => false, 'dropped_columns' => [], 'app_version' => (string) ($manifest['app_version'] ?? '')];

            // Resolve every encrypted field before staging files or deleting rows.
            // The temporary copies contain only current-key ciphertext.
            $sources = [];
            foreach ($restore as $table) {
                $file = "{$work}/db/{$table}.ndjson.gz";
                if (isset(self::ENCRYPTED_COLUMNS[$table])) {
                    $sources[$table] = $file.'.ready';
                    $count = $this->writeRows($table, $this->readRows($file), $sources[$table], $source);
                } else {
                    $sources[$table] = $file;
                    $count = iterator_count($this->readRows($file));
                }
                if ($count !== $manifest['tables'][$table]) {
                    throw new RuntimeException('The restored row count does not match the backup manifest.');
                }
            }
            if (isset($sources['client_downloads'])) {
                $downloads->prepare($archive, $this->readRows($sources['client_downloads']), $manifest['downloads'] ?? null);
            }
            $result['missing_downloads'] = $downloads->missing;
            $staged = ServerRestore::prepare($work.'/'.$serverPath);
            $result['files'] = $staged?->names() ?? [];
            $result['restart_needed'] = $staged !== null || (bool) config('idesk.embedded_hbbr');

            $connection = DB::connection();
            Schema::disableForeignKeyConstraints();
            if ($connection->getDriverName() === 'sqlite') {
                // PRAGMA foreign_keys is ignored inside a transaction; this one
                // is honoured and lets parents and children arrive in any order.
                $connection->statement('PRAGMA defer_foreign_keys = ON');
            }

            try {
                $connection->transaction(function () use ($live, $sources, $manifest, $staged, $downloads, &$result) {
                    $oldVersion = app(RelayPool::class)->lock();
                    // SKIP_TABLES excludes credentials even from the replacement loop.
                    // Never allow old tokens to follow reused numeric IDs.
                    DB::table('relay_node_credentials')->delete();
                    // These tables are excluded from both the dump and replacement.
                    // Their previous user IDs might now identify different people.
                    foreach (['device_share_sessions', 'client_tokens', 'password_resets', 'password_reset_tokens', 'oidc_auth_requests'] as $table) {
                        DB::table($table)->delete();
                    }
                    foreach (array_diff($live, self::KEEP_ON_RESTORE) as $table) {
                        $query = DB::table($table);
                        if ($table === 'settings') {
                            $query->where('key', '!=', Setting::INSTALLATION_ID);
                        }
                        $query->delete();
                    }

                    foreach ($sources as $table => $file) {
                        if (! is_file($file)) {
                            throw new RuntimeException('The backup is missing a table.');
                        }

                        $columns = array_flip(Schema::getColumnListing($table));
                        $dropped = [];
                        $batch = [];
                        $batchBytes = 0;
                        $inserted = 0;
                        $excluded = 0;

                        foreach ($this->readRows($file) as $bytes => $row) {
                            if ($table === 'settings' && ($row['key'] ?? null) === Setting::INSTALLATION_ID) {
                                throw new RuntimeException('An archive cannot replace the installation identity.');
                            }
                            // Older archives included pending links. Validate the full
                            // manifest but never reinsert a usable invitation or share.
                            if ($table === 'invitations' && empty($row['accepted_at'])) {
                                $excluded++;

                                continue;
                            }
                            if ($table === 'device_shares' && empty($row['revoked_at'])) {
                                $row['revoked_at'] = now()->toDateTimeString();
                            }
                            if ($table === 'users') {
                                // A pre-3.4 archive cannot prove ownership of a local account cache.
                                $uid = $row['account_uid'] ?? null;
                                $row['account_uid'] = is_string($uid) && Str::isUuid($uid)
                                    ? strtolower($uid) : (string) Str::uuid();
                            }
                            if ($table === 'client_downloads') {
                                $row = $downloads->restoredRow($row);
                            }
                            foreach ($row as $column => $value) {
                                if (! isset($columns[$column])) {
                                    $dropped[$column] = true;
                                    unset($row[$column]);
                                }
                            }
                            $batch[] = $row;
                            $batchBytes += $bytes;
                            if (count($batch) >= self::CHUNK || $batchBytes >= self::MAX_BATCH_BYTES) {
                                DB::table($table)->insert($batch);
                                $inserted += count($batch);
                                $batch = [];
                                $batchBytes = 0;
                            }
                        }
                        if ($batch !== []) {
                            DB::table($table)->insert($batch);
                            $inserted += count($batch);
                        }
                        if ($inserted + $excluded !== $manifest['tables'][$table]) {
                            throw new RuntimeException('The restored row count does not match the backup manifest.');
                        }

                        $result['tables']++;
                        $result['rows'] += $inserted;
                        if ($dropped !== []) {
                            $result['dropped_columns'][$table] = array_keys($dropped);
                        }
                    }
                    app(RelayNodeMigration::class)->restore(isset($sources['relay_nodes']), $oldVersion);
                    AddressBookEntry::reconcileDevices();
                    User::revokeRestoredBrowserSessions();
                    // Match ApiToken::isValid(). Report only the count, never the hashes.
                    $result['active_api_tokens'] = DB::table('api_tokens')->where('is_active', true)
                        ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                        ->count();
                    $staged?->record();
                });
                $staged = null; // The committed batch now belongs to the startup process.
                $downloads = null;
            } finally {
                Schema::enableForeignKeyConstraints();
            }

            // Anything memoised from the old rows is stale now.
            Device::flushOnlineWindowCache();
            app(OidcService::class)->forgetCaches();

            return $result;
        } finally {
            // A lost acknowledgement during COMMIT leaves its outcome
            // uncertain. Never erase a batch that may already be committed.
            try {
                $staged?->discardIfUncommitted();
                $downloads?->discardIfUncommitted();
            } finally {
                $this->removeTree($work);
            }
        }
    }

    private static function checkRowSize(int $bytes, string $file): void
    {
        if ($bytes > self::MAX_ROW_BYTES) {
            throw new RuntimeException(__('messages.backup_row_limit', ['file' => basename($file), 'mib' => self::MAX_ROW_BYTES / 1048576]));
        }
    }

    /** @return \Generator<int, array<string, mixed>> Encoded byte length => row. */
    private function readRows(string $file): \Generator
    {
        $gz = gzopen($file, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }
        try {
            // A long row may span multiple reads. Bound the buffer even if
            // a malformed archive never supplies a newline.
            while (($line = gzgets($gz, 65537)) !== false) {
                while (! str_ends_with($line, "\n")) {
                    // Allow one trailing CR at a chunk boundary.
                    self::checkRowSize(strlen($line) - (int) str_ends_with($line, "\r"), $file);
                    $part = gzgets($gz, 65537);
                    if ($part === false) {
                        break;
                    }
                    $line .= $part;
                }
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                $bytes = strlen($line);
                self::checkRowSize($bytes, $file);
                $row = json_decode($line, true);
                unset($line);
                if (! is_array($row)) {
                    throw new RuntimeException('The backup contains a damaged row in '.basename($file).'.');
                }
                yield $bytes => $row;
                unset($row);
            }
        } finally {
            gzclose($gz);
        }
    }

    /**
     * Re-encrypt a Laravel payload under the current key without changing
     * its serialization. Settings also contain ordinary plain values.
     */
    private function rekey(Encrypter $old, mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $decoded = json_decode((string) base64_decode($value, true), true);
        if (! is_array($decoded) || ! isset($decoded['iv'], $decoded['value'], $decoded['mac'])) {
            return $value;
        }

        try {
            // Raw in, raw out: the `encrypted` cast serialises before
            // encrypting and encryptString does not, and this keeps either.
            return Crypt::encrypt($old->decrypt($value, false), false);
        } catch (Throwable) {
            throw new RuntimeException('An encrypted backup value could not be decrypted. Check APP_KEY and APP_PREVIOUS_KEYS.');
        }
    }

    private function keyBytes(string $key): string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $key;
    }

    // ---- helpers ----------------------------------------------------------

    /**
     * Open a tar by its bare name from inside its own directory.
     *
     * Given an absolute path, PharData checks each dotted component on the
     * way down ("/var/www/example.com/...") as a possible archive. Under
     * open_basedir each check above the allowed tree warns, Laravel turns
     * the warning into an exception, and backup and restore both failed
     * on such hosts (PR #106). The object keeps the resolved path, so the
     * working directory is only borrowed for the constructor.
     */
    private function openTar(string $path): PharData
    {
        $previous = getcwd();
        if (! @chdir(dirname($path))) {
            throw new RuntimeException('Cannot open '.dirname($path).'.');
        }

        try {
            return new PharData(basename($path));
        } finally {
            if ($previous !== false) {
                @chdir($previous);
            }
        }
    }

    /** Release the lock even when preparing or cleaning up the workspace fails. */
    private function withLock(callable $operation): array
    {
        // Shared with the legacy command, including processes already running.
        $lock = Cache::lock('cortendesk:backup', 3600);
        if (! $lock->get()) {
            throw new RuntimeException('Another backup or restore is still running.');
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function workspace(string $purpose): string
    {
        $dir = $this->directory().'/.'.$purpose.'-'.bin2hex(random_bytes(16));
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create a private backup workspace.');
        }

        return $dir;
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        if (! @rmdir($dir)) {
            throw new RuntimeException('Failed to remove a private backup workspace.');
        }
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024).' KB';
        }

        return $bytes.' B';
    }
}
