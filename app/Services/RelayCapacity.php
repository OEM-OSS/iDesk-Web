<?php

namespace App\Services;

use App\Models\RelayNode;

/** Pure calculations. Changing declared capacity never touches hbbr's limiter. */
final class RelayCapacity
{
    public static function signature(RelayNode $node): string
    {
        return implode(':', [$node->capacity_mbps, $node->capacity_pairs, $node->warn_pct,
            $node->recover_pct, $node->limits['total'] ?? RelayLimits::DEFAULTS['total']]);
    }

    public static function unknown(RelayNode $node): array
    {
        return [
            'load_band' => $node->capacity_mbps || $node->capacity_pairs ? 'unknown' : 'unconfigured',
            'load_pct' => null, 'weight' => 100,
        ];
    }

    public static function sample(RelayNode $node, array $sample, array $previous): array
    {
        $load = null;
        if ($node->capacity_mbps && $sample['sample_ms'] > 0 && $sample['throughput_bps'] !== null) {
            // hbbr's hard limit uses a binary multiplier, declared capacity uses SI Mbps.
            $total = RelayLimits::normalize($node->limits ?? [])['total'];
            $limit = min($node->capacity_mbps * 1_000_000, $total * 1_048_576);
            $load = 100.0 * $sample['throughput_bps'] / $limit;
        }
        if ($node->capacity_pairs) {
            $load = max($load ?? 0, 100.0 * $sample['active_pairs'] / $node->capacity_pairs);
        }
        $signature = self::signature($node);
        if (($previous['signature'] ?? null) !== $signature) {
            $previous = [];
        }
        if ($load === null) {
            // Break consecutive runs without treating a missing rate as recovery.
            return self::unknown($node) + [
                'signature' => $signature, 'high' => $previous['high'] ?? false,
                'prior_weight' => $previous['prior_weight'] ?? $previous['weight'] ?? 100,
            ];
        }
        $high = $previous['high'] ?? false;
        $warn = $load >= $node->warn_pct ? min(3, ($previous['warn'] ?? 0) + 1) : 0;
        $recover = $load <= $node->recover_pct ? min(5, ($previous['recover'] ?? 0) + 1) : 0;
        $high = $warn >= 3 || ($high && $recover < 5);
        $reduced = $recover > 0 && $high
            ? ($previous['prior_weight'] ?? $previous['weight'])
            : (int) max(5, 5 * round((100 - $load) / 5));

        return [
            'signature' => $signature, 'warn' => $warn, 'recover' => $recover, 'high' => $high,
            'load_band' => $high ? ($load >= 100 ? 'saturated' : 'high') : 'normal',
            'load_pct' => round($load, 2),
            'weight' => $high ? min(95, $reduced) : 100,
        ];
    }
}
