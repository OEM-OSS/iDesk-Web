<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;

/** Keep telemetry, admission and each transport's reachability independent. */
final class RelayHealth
{
    public function status(RelayNode $node, array $summary): array
    {
        $epoch = $summary['epoch'] ?? Setting::get('relay_runtime_epoch', '0');
        $sample = app(RelayRuntime::class)->status($node, $epoch);
        $schedule = $summary['scheduling'] ?? (Setting::get('relay_capacity_scheduling') === '1');
        $fresh = $sample['heartbeat'] === 'fresh';
        $wss = app(RelayWssProbe::class)->status($node, $epoch);

        return [
            'tcp' => $summary['probes'][strtolower($node->node_uid)] ?? null,
            'wss' => $wss,
            'drain' => $this->drain($node, $sample, $summary),
            'weight' => $schedule && $fresh ? max(1, min(100, (int) $sample['weight'])) : 100,
        ] + $sample;
    }

    private function drain(RelayNode $node, array $sample, array $summary): string
    {
        if (! $node->draining) {
            return 'off';
        }
        if ($node->kind === 'legacy') {
            return 'legacy';
        }
        if ($sample['heartbeat'] !== 'fresh' || ! $node->credential || $node->credential->revoked_at) {
            return 'unknown';
        }

        // An empty but acknowledged pool is valid when the last node drains.
        return ($summary['applied_version'] ?? null) !== null
            && $summary['applied_version'] === $summary['version']
            && $node->applied_version === $node->config_version
            && $node->key_fingerprint !== null
            && $node->key_fingerprint === RelayNodeManager::fingerprint()
            && ($sample['applied_version'] ?? null) === $node->config_version
            && ($sample['accepting_new_pairs'] ?? null) === false
            && ($sample['active_pairs'] ?? null) === 0
            && ($sample['waiting_pairs'] ?? null) === 0
            && ($sample['drain_samples'] ?? 0) >= 2
            ? 'drained' : 'pending';
    }
}
