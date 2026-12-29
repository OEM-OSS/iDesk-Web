<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Process\Process;
use Throwable;

/** A TLS/Upgrade check only. Never submit a relay request or use a console credential. */
class RelayWssProbe
{
    private const ROUND_MS = 15_000;
    private const NODE_MS = 3_000;
    private const TTL = 300;

    public function status(RelayNode $node, ?string $epoch = null): string
    {
        if (! $node->wss_probe_enabled || ! $node->ws_url) {
            return 'disabled';
        }

        try {
            $entry = Cache::store('relay_runtime')->get($this->key($node, $epoch ?? Setting::get('relay_runtime_epoch', '0')));

            return $entry['status'] ?? 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private function key(RelayNode $node, string $epoch): string
    {
        return 'relay:wss:'.$epoch.':'.$node->node_uid.':'.hash('sha256', $node->ws_url);
    }

    protected function nowMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }

    /** Nodes arrive in stable ID order. Advance past timed-out nodes so a slow prefix cannot starve the rest. */
    public function sweep(iterable $nodes): void
    {
        $end = $this->nowMs() + self::ROUND_MS;
        $epoch = Setting::get('relay_runtime_epoch', '0');
        $cache = Cache::store('relay_runtime');
        $cursor = 'relay:wss:cursor:'.$epoch;
        $start = (int) $cache->get($cursor, 0);
        $targets = collect($nodes)->filter(fn (RelayNode $node) => $node->enabled && ! $node->draining
            && $node->wss_probe_enabled && $node->ws_url)->values();
        if ($targets->isEmpty()) {
            return;
        }

        $count = $targets->count();
        // The scheduler grants one bounded sweep per minute. Remember the
        // previous observation even when every node takes its whole budget.
        $perSweep = max(1, intdiv(self::ROUND_MS, self::NODE_MS));
        $roundSeconds = (int) ceil($count / $perSweep) * 60;
        $ttl = max(self::TTL, 2 * $roundSeconds);
        for ($offset = 0; $offset < $count; $offset++) {
            $index = ($start + $offset) % $count;
            if ($this->nowMs() >= $end) {
                $cache->put($cursor, $index, 86400);

                return;
            }
            $node = $targets[$index];
            $key = $this->key($node, $epoch);
            $entry = $cache->get($key);
            $at = now()->getTimestamp();
            // A node near the end of a 15-second sweep may run first next minute.
            if ($entry && $at - $entry['at'] < 45) {
                continue;
            }
            $now = $this->nowMs();
            if ($end - $now < self::NODE_MS) {
                $cache->put($cursor, $index, 86400);

                return;
            }

            try {
                // Reserve a small margin for process teardown and cache writes.
                $ok = $this->probe($node, $now + self::NODE_MS - 100);
            } catch (Throwable) {
                $ok = false;
            }
            $status = $entry['status'] ?? 'unknown';
            if (($entry['ok'] ?? null) === $ok) {
                $status = $ok ? 'ok' : 'down';
            }
            $cache->put($key, compact('ok', 'at', 'status'), $ttl);
        }
    }

    /** Only the local relay may use an explicit loopback endpoint. Do not authorize LANs implicitly. */
    public static function allowed(string $ip, bool $embedded): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP) || IpUtils::checkIp($ip, '::ffff:0:0/96')) {
            return false;
        }
        if (IpUtils::checkIp($ip, ['127.0.0.0/8', '::1'])) {
            return $embedded;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($ip, [
                '0.0.0.0/8', '10.0.0.0/8', '169.254.0.0/16', '168.63.129.16', '100.64.0.0/10',
                '172.16.0.0/12', '192.168.0.0/16', '224.0.0.0/4',
                '::/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16',
                'fc00::/7', 'fe80::/10', 'ff00::/8',
            ]);
    }

    /** Native DNS has no per-call timeout. Bound it in an isolated CLI process with fixed code and argv. */
    protected function resolve(string $host, int $deadline): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $resolver = <<<'PHP'
        $records = dns_get_record($argv[1], DNS_A | DNS_AAAA);
        if ($records === false) {
            exit(1);
        }
        echo json_encode(array_merge(array_column($records, 'ip'), array_column($records, 'ipv6')));
        PHP;
        $child = new Process([PHP_BINARY, '-r', $resolver, '--', $host]);
        $child->start();
        try {
            while ($child->isRunning()) {
                if ($this->nowMs() >= $deadline) {
                    return [];
                }
                usleep(5000);
            }

            return $child->isSuccessful() ? (json_decode($child->getOutput(), true) ?: []) : [];
        } finally {
            if ($child->isRunning()) {
                $child->stop(0, 9);
            }
        }
    }

    protected function probe(RelayNode $node, int $deadline): bool
    {
        if (! RelayNodeValidation::validUrl($node->ws_url, 'wss')) {
            return false;
        }
        $parts = parse_url($node->ws_url);
        $host = RelayAddress::host($parts['host']);
        $addresses = $this->resolve($host, $deadline);
        foreach ($addresses as $ip) {
            if (! self::allowed($ip, $node->kind === 'embedded' && config('idesk.embedded_hbbr'))) {
                return false;
            }
        }

        $url = 'https://'.RelayAddress::format($host, $parts['port'] ?? 443)
            .($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        foreach (array_unique($addresses) as $ip) {
            $remaining = $deadline - $this->nowMs();
            if ($remaining <= 0) {
                break;
            }
            if ($this->upgrade($url, $ip, $remaining)) {
                return true;
            }
        }

        return false;
    }

    protected function upgrade(string $url, string $ip, int $budgetMs): bool
    {
        $key = base64_encode(random_bytes(16));
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $curl = curl_init($url);
        $headers = '';
        $complete = false;
        if (! curl_setopt_array($curl, [
            // CONNECT_TO changes only the physical destination. Keep the original Host, SNI and certificate name.
            CURLOPT_CONNECT_TO => ['::'.$address.':'],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT_MS => $budgetMs,
            CURLOPT_HTTPHEADER => [
                'Connection: Upgrade', 'Upgrade: websocket', 'Sec-WebSocket-Version: 13',
                'Sec-WebSocket-Key: '.$key,
            ],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$complete): int {
                if ($line === "\r\n") {
                    $complete = true;

                    return 0; // Close immediately at the end of the response headers.
                }
                $headers .= $line;

                return strlen($headers) <= 16384 ? strlen($line) : 0;
            },
            CURLOPT_WRITEFUNCTION => static fn () => 0,
        ])) {
            return false;
        }
        curl_exec($curl);

        return $complete && self::accepted($headers, $key);
    }

    public static function accepted(string $headers, string $key): bool
    {
        $accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

        return preg_match('~^HTTP/1\.1 101(?: |\r)~', $headers)
            && preg_match('/^Upgrade:[ \t]*websocket[ \t]*\r$/im', $headers)
            && preg_match('/^Connection:[ \t]*(?:[^\r\n]*,)?[ \t]*Upgrade[ \t]*(?:,[^\r\n]*)?\r$/im', $headers)
            && preg_match('/^Sec-WebSocket-Accept:[ \t]*([^\r\n \t]+)[ \t]*\r$/im', $headers, $match)
            && hash_equals($accept, $match[1]);
    }
}
