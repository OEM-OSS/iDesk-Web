<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Services\RelayNodeManager;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** A heartbeat only reads authoritative identity. No transaction, row lock or last_used_at write. */
final class VerifyRelayHeartbeat extends VerifyRelayNode
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(strlen($request->getContent()) > 4096, 413);
        abort_unless($request->isJson(), 415);
        [$id, $digest] = $this->lookup($request);
        $epoch = Setting::get('relay_runtime_epoch', '0');
        $node = $this->authenticate($request, $id, $digest, false);
        $bucket = 'relay:heartbeat-limit:'.$epoch.':'.$node->node_uid.':'.$node->credential->generation;

        try {
            $store = Cache::store('relay_runtime');
            $retry = $store->lock($bucket.':lock', 2)->block(1, static function () use ($store, $bucket): int {
                $limiter = new RateLimiter($store);
                if ($limiter->tooManyAttempts($bucket, 300)) {
                    return max(1, $limiter->availableIn($bucket));
                }
                $limiter->hit($bucket, 60);

                return 0;
            });
        } catch (Throwable) {
            abort(503);
        }
        if ($retry > 0) {
            return response()->json(['error' => 'rate-limited'], 429, ['Retry-After' => $retry]);
        }

        // The first sample may beat the GET that confirms admission.
        $fingerprint = RelayNodeManager::fingerprint();
        abort_unless($fingerprint, 503);
        abort_unless(hash_equals($fingerprint, (string) $node->key_fingerprint)
            && hash_equals($fingerprint, (string) $request->header('X-IDesk-Key-Fingerprint')), 409);
        $sample = json_decode($request->getContent(), true);
        abort_unless(is_array($sample), 422);
        $boot = $sample['boot_id'] ?? null;
        $bound = $node->credential->boot_id;
        abort_unless(is_string($boot) && $bound !== null, 409);
        if (! hash_equals($bound, $boot)) {
            return response()->json(['error' => 'boot-superseded'], 409, ['X-IDesk-Boot-Superseded' => '1']);
        }
        $request->attributes->set('relay_heartbeat', $sample);
        $request->attributes->set('relay_runtime_epoch', $epoch);

        return $next($request);
    }
}
