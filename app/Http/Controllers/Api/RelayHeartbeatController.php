<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RelayRuntime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RelayHeartbeatController extends Controller
{
    public function __invoke(Request $request, RelayRuntime $runtime): Response
    {
        // Validate the JSON types as sent, before trimming or string-to-null conversion.
        $sample = $request->attributes->get('relay_heartbeat');
        abort_unless(is_array($sample) && ($sample['schema'] ?? null) === 1
            && is_bool($sample['accepting_new_pairs'] ?? null), 422);
        foreach (['seq', 'uptime_ms', 'sample_ms', 'applied_version', 'active_pairs', 'waiting_pairs'] as $field) {
            abort_unless(is_int($sample[$field] ?? null) && $sample[$field] >= 0, 422);
        }
        abort_unless($sample['seq'] > 0 && $sample['applied_version'] > 0, 422);
        foreach (['throughput_bps', 'rss_bytes'] as $field) {
            abort_unless(array_key_exists($field, $sample)
                && ($sample[$field] === null || (is_int($sample[$field]) && $sample[$field] >= 0)), 422);
        }
        $cpu = $sample['cpu_pct'] ?? null;
        abort_unless(array_key_exists('cpu_pct', $sample) && ($cpu === null ||
            ((is_float($cpu) || is_int($cpu)) && $cpu >= 0 && $cpu <= 100)), 422);
        $bytes = $sample['forwarded_bytes_total'] ?? null;
        abort_unless(is_string($bytes) && preg_match('/^(0|[1-9][0-9]{0,19})$/D', $bytes)
            && (strlen($bytes) < 20 || strcmp($bytes, '18446744073709551615') <= 0), 422);

        $node = $request->attributes->get('authenticated_relay');
        $key = $runtime->key($node, $request->attributes->get('relay_runtime_epoch'));
        try {
            $store = Cache::store('relay_runtime');
            $accepted = $store->lock($key.':lock', 3)->block(1,
                fn () => $runtime->accept($store, $key, $node, $sample));
        } catch (Throwable) {
            abort(503);
        }

        return $accepted
            ? response()->json(['accepted' => true, 'interval_seconds' => 10])
            : response()->noContent();
    }
}
