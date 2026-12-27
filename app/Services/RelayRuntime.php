<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class RelayRuntime
{
    private const METRICS = [
        'seq', 'uptime_ms', 'sample_ms', 'applied_version', 'accepting_new_pairs',
        'active_pairs', 'waiting_pairs', 'forwarded_bytes_total', 'throughput_bps',
        'cpu_pct', 'rss_bytes',
    ];

    public function key(RelayNode $node, ?string $epoch = null): string
    {
        $credential = $node->credential;
        $epoch ??= Setting::get('relay_runtime_epoch', '0');

        return 'relay:sample:'.hash('sha256', implode('|', [
            $epoch, $node->node_uid, $credential->generation, $credential->instance_uid, $credential->boot_id,
        ]));
    }

    /** Start the timeout clock, without resetting the sequence on same-boot re-registration. */
    public function registered(RelayNode $node): void
    {
        try {
            Cache::store('relay_runtime')->add($this->key($node), ['registered' => now()->timestamp], 86400);
        } catch (Throwable) {
            // Telemetry availability must never gate registration or configuration.
        }
    }

    /** Called with the per-boot lock held. Duplicates cannot refresh timestamps or counters. */
    public function accept(Repository $cache, string $key, RelayNode $node, array $sample): bool
    {
        $last = $cache->get($key, []);
        if (($last['sample']['seq'] ?? 0) >= $sample['seq']) {
            return false;
        }

        $time = now()->timestamp;
        $gap = $time - ($last['received'] ?? $last['registered'] ?? $time);
        $continuous = $gap >= 0 && $gap <= 30;
        $recovering = $gap > 60 || ($last['recovering'] ?? false);
        $empty = $node->draining && $sample['applied_version'] === $node->config_version
            && ! $sample['accepting_new_pairs'] && $sample['active_pairs'] === 0 && $sample['waiting_pairs'] === 0;
        $sameVersion = ($last['sample']['applied_version'] ?? null) === $node->config_version;
        $previous = $sameVersion && $continuous ? $last['empty'] : 0;

        $record = [
            'received' => $time,
            'sample' => Arr::only($sample, self::METRICS),
            'recovering' => $recovering && ! ($continuous && ($last['recovering'] ?? false)),
            'empty' => $empty ? min(2, $previous + 1) : 0,
            'capacity' => RelayCapacity::sample($node, $sample, $continuous ? ($last['capacity'] ?? []) : []),
            'bucket' => $this->aggregate($cache, $key, $last['bucket'] ?? null, $time, $sample),
        ];
        if (! $cache->put($key, $record, 86400)) {
            throw new RuntimeException('Relay metrics unavailable.');
        }

        return true;
    }

    public function status(RelayNode $node, ?string $epoch = null): array
    {
        $unknown = ['heartbeat' => 'unknown', 'drain_samples' => 0, 'received_at' => null]
            + RelayCapacity::unknown($node) + array_fill_keys(self::METRICS, null);
        if ($node->kind === 'legacy' || ! $node->credential?->boot_id) {
            return ['heartbeat' => $node->registered_at || $node->kind === 'legacy' ? 'unsupported' : 'unknown'] + $unknown;
        }
        if ($node->credential->revoked_at) {
            return $unknown;
        }
        try {
            $data = Cache::store('relay_runtime')->get($this->key($node, $epoch));
        } catch (Throwable) {
            return $unknown;
        }
        if (! $data) {
            return $unknown;
        }
        $time = $data['received'] ?? null;
        $age = now()->timestamp - ($time ?? $data['registered']);
        if ($age > 60 || ($data['recovering'] ?? false)) {
            return ['heartbeat' => 'timeout', 'received_at' => $time] + $unknown;
        }
        if ($time === null || $age < 0) {
            return $unknown;
        }
        if ($age > 30) {
            return ['heartbeat' => 'delayed', 'received_at' => $time] + $unknown;
        }

        $capacity = $data['capacity'];
        $load = ($capacity['signature'] ?? null) === RelayCapacity::signature($node)
            ? Arr::only($capacity, ['load_band', 'weight', 'load_pct'])
            : RelayCapacity::unknown($node);

        return [
            'heartbeat' => 'fresh', 'received_at' => $time,
            'drain_samples' => $node->draining && $data['sample']['applied_version'] === $node->config_version
                ? $data['empty'] : 0,
        ] + $load + $data['sample'];
    }

    // Only the active five-minute aggregate travels with the latest sample.
    // Completed aggregates are read/written once per window, never per packet.
    private function aggregate(Repository $cache, string $key, ?array $bucket, int $time, array $sample): array
    {
        $start = intdiv($time, 300) * 300;
        if ($bucket && $bucket['time'] !== $start) {
            $history = $cache->get($key.':trend', []);
            $history[$bucket['time']] = $this->point($bucket);
            $history = $this->recent($history, $start);
            unset($history[$start]);
            if (! $cache->put($key.':trend', $history, 90000)) {
                throw new RuntimeException('Relay trend unavailable.');
            }
            $bucket = null;
        }

        $bucket ??= [
            'time' => $start, 'samples' => 0, 'pairs' => 0, 'peak_pairs' => 0,
            'weighted' => 0.0, 'ms' => 0, 'peak_bps' => null,
        ];
        $bucket['samples']++;
        $bucket['pairs'] += $sample['active_pairs'];
        $bucket['peak_pairs'] = max($bucket['peak_pairs'], $sample['active_pairs']);
        if ($sample['sample_ms'] > 0 && $sample['throughput_bps'] !== null) {
            $bucket['ms'] += $sample['sample_ms'];
            $bucket['weighted'] += $sample['throughput_bps'] * $sample['sample_ms'];
            $bucket['peak_bps'] = max($bucket['peak_bps'] ?? 0, $sample['throughput_bps']);
        }

        return $bucket;
    }

    private function point(array $bucket): array
    {
        return [
            'time' => $bucket['time'], 'samples' => $bucket['samples'],
            'avg_bps' => $bucket['ms'] > 0 ? (int) round($bucket['weighted'] / $bucket['ms']) : null,
            'peak_bps' => $bucket['peak_bps'],
            'avg_pairs' => round($bucket['pairs'] / $bucket['samples'], 2),
            'peak_pairs' => $bucket['peak_pairs'],
        ];
    }

    private function recent(array $history, int $start): array
    {
        return array_filter($history, static fn ($t) => $t > $start - 86400 && $t <= $start, ARRAY_FILTER_USE_KEY);
    }

    public function trend(RelayNode $node): array
    {
        if (! $node->credential?->boot_id || $node->credential->revoked_at) {
            return [];
        }
        try {
            $cache = Cache::store('relay_runtime');
            $key = $this->key($node);
            $current = $cache->get($key);
            $history = $cache->get($key.':trend', []);
            if (isset($current['bucket'])) {
                $history[$current['bucket']['time']] = $this->point($current['bucket']);
            }
            ksort($history);

            return array_values($this->recent($history, intdiv(now()->timestamp, 300) * 300));
        } catch (Throwable) {
            return [];
        }
    }
}
