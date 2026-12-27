<?php

namespace App\Services;

use App\Models\RelayNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Prepare the embedded relay while the HTTP endpoint is still offline. */
final class RelayNodeBootstrap
{
    public function __construct(
        private RelayNodeMigration $migration,
        private RelayNodeManager $manager,
        private RelayPool $pool,
    ) {}

    public function bootstrap(): ?string
    {
        if (config('idesk.embedded_hbbs') && $this->pool->pendingRestore()) {
            throw new RuntimeException('Apply the pending server restore before relay bootstrap.');
        }
        if (! config('idesk.embedded_hbbr')) {
            $this->migration->migrate();

            return null;
        }

        $dir = (string) config('idesk.relay_local_dir');
        $mask = umask(0077);
        try {
            if ($dir === '' || is_link($dir)
                || (! is_dir($dir) && ! @mkdir($dir, 0700) && ! is_dir($dir))
                || ! chmod($dir, 0700)) {
                throw new RuntimeException('Cannot prepare the private relay directory.');
            }
            $path = $dir.'/.bootstrap.lock';
            $this->checkFile($path);
            $lock = fopen($path, 'c');
            if (! $lock) {
                throw new RuntimeException('Cannot open the local relay lock.');
            }
            try {
                if (! chmod($path, 0600) || ! flock($lock, LOCK_EX)) {
                    throw new RuntimeException('Cannot lock the local relay directory.');
                }
                $this->migration->migrate();
                $this->importLists($dir);

                return DB::transaction(fn () => $this->prepare($dir));
            } finally {
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }

    private function prepare(string $dir): string
    {
        // Match the lock order used by the node manager and registration.
        $this->pool->lock();
        $node = RelayNode::where('kind', 'embedded')->lockForUpdate()->firstOrFail();
        $credential = $node->credential()->lockForUpdate()->first();
        $token = $this->read($dir.'/node_token', 258);
        $instance = $this->read($dir.'/instance_uid', 38);
        if (! $credential || $credential->revoked_at
            || ! preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token)
            || ! hash_equals((string) $credential->token_hash, hash('sha256', $token))
            || ! Str::isUuid($instance) || $instance === '00000000-0000-0000-0000-000000000000'
            || $instance !== $credential->instance_uid) {
            // A restored DB has no credentials. A failed commit can also leave
            // newer files than the DB. Both cases require a fresh binding.
            $token = $this->manager->issue($node);
            $instance = (string) Str::uuid();
            $node->credential()->firstOrFail()->update(['instance_uid' => $instance]);
        }

        $config = $this->manager->configuration($node);
        $fingerprint = hash('sha256', base64_decode($config['public_key'], true));
        $port = (int) config('idesk.http_port');
        if ($port < 1 || $port > 65535 || $config['listen']['port'] !== config('idesk.hbbr_port')) {
            throw new RuntimeException('Local relay ports do not match the deployment.');
        }
        // Keep this format byte-compatible with relay_node/snapshot.rs.
        // The Rust URL parser removes the default HTTP port and trailing slash.
        $snapshot = json_encode([
            'schema' => 1,
            'node_uid' => $node->node_uid,
            'instance_uid' => $instance,
            'node_url' => 'http://127.0.0.1'.($port === 80 ? '' : ':'.$port),
            'token_binding' => hash_hmac('sha256', "idesk-node-v1\n{$node->node_uid}\n{$instance}", $token),
            'key_fingerprint' => $fingerprint,
            'revoked' => false,
            'config_version' => $config['config_version'],
            'config' => $config,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($snapshot) > 65536) {
            throw new RuntimeException('Local relay snapshot exceeds the server limit.');
        }
        $this->replace($dir.'/node_token', $token);
        $this->replace($dir.'/instance_uid', $instance);
        $this->replace($dir.'/node_snapshot.json', $snapshot);

        // Writing files proves nothing about the running sockets. Only the
        // authenticated register and config requests can confirm this node.
        return $node->node_uid;
    }

    private function importLists(string $dir): void
    {
        $old = (string) config('idesk.server_dir');
        foreach (['blacklist.txt', 'blocklist.txt'] as $name) {
            $path = $dir.'/'.$name;
            $this->checkFile($path);
            if (is_file($path)) {
                if (! chmod($path, 0600)) {
                    throw new RuntimeException('Cannot protect the local relay list.');
                }
            } elseif ($old !== '' && file_exists($old.'/'.$name)) {
                $this->checkFile($old.'/'.$name);
                $data = file_get_contents($old.'/'.$name);
                if ($data === false) {
                    throw new RuntimeException('Cannot read the previous relay list.');
                }
                $this->replace($path, $data);
            }
        }
    }

    private function checkFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && (! is_file($path) || (stat($path)['nlink'] ?? null) !== 1))) {
            throw new RuntimeException('Expected a private regular file in the relay directory.');
        }
    }

    private function read(string $path, int $limit): string
    {
        $this->checkFile($path);
        if (! is_file($path)) {
            return '';
        }
        $data = file_get_contents($path, false, null, 0, $limit + 1);
        if ($data === false) {
            throw new RuntimeException('Cannot read the local relay credentials.');
        }

        return strlen($data) > $limit ? '' : rtrim($data, "\r\n");
    }

    private function replace(string $path, #[\SensitiveParameter] string $data): void
    {
        $this->checkFile($path);
        $temp = $path.'.'.bin2hex(random_bytes(12));
        $file = fopen($temp, 'xb');
        if (! $file) {
            throw new RuntimeException('Cannot create a local relay file.');
        }
        try {
            if (! chmod($temp, 0600) || fwrite($file, $data) !== strlen($data)
                || ! fflush($file) || ! fsync($file) || ! rename($temp, $path)) {
                throw new RuntimeException('Cannot persist local relay state.');
            }
        } finally {
            fclose($file);
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
