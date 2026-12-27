<?php

namespace App\Services\Backups;

use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;

/**
 * Only a batch recorded in the same transaction as the console rows is
 * eligible for adoption. Neither a failed restore nor an interrupted copy
 * can publish files just by leaving them on the server volume.
 */
final class ServerRestore
{
    private array $hashes = [];

    private function __construct(private string $dir, private string $batch) {}

    public static function ensureNonePending(): void
    {
        if (DB::table('pending_server_restores')->exists()) {
            throw new RuntimeException('A server restore is pending. Restart the container before another backup or restore.');
        }
    }

    /** Read-only preflight for a missing live database. Adoption rechecks the whole batch. */
    public static function hasStagedPeers(): bool
    {
        $db = DB::connection();
        if (! $db->getSchemaBuilder()->hasTable('pending_server_restores')) {
            return false;
        }
        $row = $db->table('pending_server_restores')->where('id', 1)->first();
        if (! $row || ! preg_match('/\A[a-f0-9]{32}\z/', $row->batch)) {
            return false;
        }
        $hashes = json_decode($row->hashes, true, flags: JSON_THROW_ON_ERROR);
        $dir = config('idesk.server_dir').'/.idesk-restore-'.$row->batch;
        $path = $dir.'/db_v2.sqlite3';

        return isset($hashes['db_v2.sqlite3']) && is_string($hashes['db_v2.sqlite3'])
            && ! is_link($dir) && ! is_link($path) && is_file($path) && filesize($path) > 0
            && hash_file('sha256', $path) === $hashes['db_v2.sqlite3'];
    }

    public static function prepare(string $source): ?self
    {
        if (! is_dir($source)) {
            return null;
        }
        $server = self::serverDirectory();
        $private = $source.'/id_ed25519';
        if (! is_file($private)) {
            throw new RuntimeException('The backup is missing the server private key.');
        }
        $public = self::validateIdentity($private);
        $pubFile = $source.'/id_ed25519.pub';
        if (is_file($pubFile) && trim((string) file_get_contents($pubFile)) !== $public) {
            throw new RuntimeException('The backup server keys do not match.');
        }
        // Some older archives contain only the private key used by hbbs.
        if (! is_file($pubFile) && file_put_contents($pubFile, $public) !== strlen($public)) {
            throw new RuntimeException('Could not prepare the server public key.');
        }
        if (is_file($source.'/db_v2.sqlite3')) {
            self::validatePeers($source.'/db_v2.sqlite3');
        } else {
            self::requireMatchingPeers($server, $public);
        }

        $batch = bin2hex(random_bytes(16));
        $dir = $server.'/.idesk-restore-'.$batch;
        if (! @mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create a private restore directory on the server volume.');
        }
        $staged = new self($dir, $batch);
        try {
            foreach (BackupService::SERVER_FILES as $name) {
                $from = $source.'/'.$name;
                if (! is_file($from)) {
                    continue;
                }
                $to = $dir.'/'.$name;
                $digest = hash_file('sha256', $from);
                if ($digest === false || ! @copy($from, $to) || ! @chmod($to, $name === 'id_ed25519.pub' ? 0644 : 0600)
                    || hash_file('sha256', $to) !== $digest) {
                    throw new RuntimeException("Could not stage {$name} on the server volume.");
                }
                $staged->hashes[$name] = $digest;
            }
        } catch (Throwable $e) {
            $staged->discard();
            throw $e;
        }

        return $staged;
    }

    private static function serverDirectory(): string
    {
        $server = (string) config('idesk.server_dir');
        if ($server === '' || is_link($server) || ! is_dir($server) || ! is_writable($server)) {
            throw new RuntimeException('Server files require a writable server directory.');
        }
        foreach (BackupService::SERVER_FILES as $name) {
            $path = $server.'/'.$name;
            if (file_exists($path.'.restore') || is_link($path.'.restore')) {
                throw new RuntimeException('Unverified legacy .restore files found. Preserve them offline and restore again from the archive.');
            }
            if (is_link($path) || (file_exists($path) && ! is_file($path))) {
                throw new RuntimeException("Invalid server file destination: {$name}.");
            }
        }
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            $path = $server.'/db_v2.sqlite3'.$suffix;
            if (is_link($path) || (file_exists($path) && ! is_file($path))) {
                throw new RuntimeException('Invalid peer database sidecar.');
            }
        }

        return $server;
    }

    // Older identity-only archives cannot replace the owner of an unrelated
    // peer database. Check again at adoption in case the volume was changed.
    private static function requireMatchingPeers(string $server, string $public): void
    {
        $key = $server.'/id_ed25519';
        $peers = $server.'/db_v2.sqlite3';
        if (! is_file($key) || ! is_file($peers) || ! hash_equals(self::validateIdentity($key), $public)) {
            throw new RuntimeException('A backup without a peer database requires the same server identity and its original peer database.');
        }
        self::validatePeers($peers);
    }

    public static function validateIdentity(string $file): string
    {
        $encoded = trim((string) file_get_contents($file));
        $secret = base64_decode($encoded, true);
        if ($secret === false || strlen($secret) !== 64 || base64_encode($secret) !== $encoded) {
            throw new RuntimeException('The backup contains an invalid server private key.');
        }
        $pair = sodium_crypto_sign_seed_keypair(substr($secret, 0, 32));
        if (! hash_equals(sodium_crypto_sign_secretkey($pair), $secret)) {
            throw new RuntimeException('The backup contains an inconsistent server private key.');
        }
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $mounted = (string) config('idesk.private_key_file');
        if ($mounted !== '') {
            // Docker secrets may only be readable by the entrypoint. Its
            // validated public key pins that identity without exposing it.
            $matches = is_readable($mounted)
                ? hash_equals(str_replace([" ", "\r", "\n"], '', (string) file_get_contents($mounted)), $encoded)
                : hash_equals((string) config('idesk.mounted_public_key'), $public);
            if (! $matches) {
                throw new RuntimeException('The backup conflicts with IDESK_PRIVATE_KEY_FILE.');
            }
        }
        $advertised = (string) config('idesk.public_key');
        if (! config('idesk.public_key_derived') && $advertised !== '' && $advertised !== $public) {
            throw new RuntimeException('The backup conflicts with IDESK_PUBLIC_KEY.');
        }

        return $public;
    }

    /** A read-only startup probe. An empty schema may occur before hbbs finishes its first CREATE TABLE. */
    public static function peerState(string $path): string
    {
        try {
            $flags = PHP_VERSION_ID >= 80400 ? Sqlite::ATTR_OPEN_FLAGS : PDO::SQLITE_ATTR_OPEN_FLAGS;
            $db = new PDO('sqlite:'.$path, null, null, [
                $flags => PHP_VERSION_ID >= 80400 ? Sqlite::OPEN_READONLY : PDO::SQLITE_OPEN_READONLY,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 2,
            ]);
            $db->exec('PRAGMA trusted_schema = OFF');
            $db->exec('PRAGMA query_only = ON');
            if (! $db->query('SELECT 1 FROM sqlite_schema LIMIT 1')->fetchColumn()) {
                return 'empty';
            }
            self::checkPeerSchema($db);

            return 'ready';
        } catch (Throwable) {
            return 'invalid';
        }
    }

    private static function checkPeerSchema(PDO $db): void
    {
        if (! $db->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='peer' AND sql LIKE 'CREATE TABLE %'")->fetchColumn()) {
            throw new RuntimeException();
        }
        $db->query('SELECT guid, id, uuid, pk, user, status, info, created_at FROM peer LIMIT 0');
    }

    public static function validatePeers(string $path): void
    {
        try {
            $db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA trusted_schema = OFF');
            $db->exec('PRAGMA query_only = ON');
            if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                throw new RuntimeException();
            }
            self::checkPeerSchema($db);
        } catch (Throwable) {
            throw new RuntimeException('The backup contains an invalid server peer database.');
        }
    }

    public function names(): array
    {
        return array_keys($this->hashes);
    }

    public function record(): void
    {
        DB::table('pending_server_restores')->insert([
            'id' => 1, 'batch' => $this->batch, 'hashes' => json_encode($this->hashes, JSON_THROW_ON_ERROR),
        ]);
    }

    public function discardIfUncommitted(): void
    {
        try {
            if (! DB::table('pending_server_restores')->useWritePdo()->where('batch', $this->batch)->exists()) {
                $this->discard();
            }
        } catch (Throwable) {
            // A private orphan is harmless. Preserve the original exception.
        }
    }

    private function discard(): void
    {
        foreach (BackupService::SERVER_FILES as $name) {
            @unlink($this->dir.'/'.$name);
        }
        @rmdir($this->dir);
    }

    /** Run only while the embedded server is stopped. Retry safely after interruption. */
    public static function adopt(): void
    {
        DB::transaction(function () {
            $row = DB::table('pending_server_restores')->where('id', 1)->lockForUpdate()->first();
            if (! $row) {
                return;
            }
            $server = self::serverDirectory();
            $hashes = json_decode($row->hashes, true, flags: JSON_THROW_ON_ERROR);
            if (! preg_match('/\A[a-f0-9]{32}\z/', $row->batch) || ! is_array($hashes)
                || ! isset($hashes['id_ed25519'], $hashes['id_ed25519.pub'])
                || array_diff(array_keys($hashes), BackupService::SERVER_FILES)) {
                throw new RuntimeException('Invalid pending server restore.');
            }
            $dir = $server.'/.idesk-restore-'.$row->batch;
            if (is_link($dir)) {
                throw new RuntimeException('Invalid server restore directory.');
            }
            // Verify every file before the first swap. After a crash, a file
            // already renamed into place must still have the committed digest.
            $paths = [];
            foreach ($hashes as $name => $digest) {
                $path = $dir.'/'.$name;
                if (is_link($path)) {
                    throw new RuntimeException('Invalid server restore file.');
                }
                if (! file_exists($path)) {
                    $path = $server.'/'.$name;
                }
                if (! is_file($path) || hash_file('sha256', $path) !== $digest) {
                    throw new RuntimeException("Missing or damaged server restore file: {$name}.");
                }
                $paths[$name] = $path;
            }
            $public = self::validateIdentity($paths['id_ed25519']);
            if (! isset($paths['db_v2.sqlite3'])) {
                self::requireMatchingPeers($server, $public);
            }
            // A snapshot belongs to the previous console and peer database.
            // Remove it before swapping files and consuming the pending row.
            $policy = $server.'/policy_snapshot.json';
            $localDir = (string) config('idesk.relay_local_dir');
            $snapshot = $localDir.'/node_snapshot.json';
            if (config('idesk.embedded_hbbr') && $localDir !== '' && (is_link($localDir)
                || ((file_exists($snapshot) || is_link($snapshot)) && ! @unlink($snapshot)))) {
                throw new RuntimeException('Cannot remove the previous local relay snapshot.');
            }
            if ((file_exists($policy) || is_link($policy)) && ! @unlink($policy)) {
                throw new RuntimeException('Cannot remove the previous server policy snapshot.');
            }
            foreach ($paths as $name => $path) {
                $destination = $server.'/'.$name;
                if ($path !== $destination && ! rename($path, $destination)) {
                    throw new RuntimeException("Cannot apply restored {$name}.");
                }
                if ($name === 'db_v2.sqlite3') {
                    foreach (['-wal', '-shm', '-journal'] as $suffix) {
                        if ((file_exists($destination.$suffix) || is_link($destination.$suffix)) && ! unlink($destination.$suffix)) {
                            throw new RuntimeException('Cannot remove old peer database sidecars.');
                        }
                    }
                }
            }
            @rmdir($dir);
            DB::table('pending_server_restores')->where('id', 1)->delete();
        });
    }
}
