<?php

namespace App\Http\Middleware;

use App\Models\RelayNode;
use App\Models\RelayNodeCredential;
use App\Services\RelayPool;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class VerifyRelayNode
{
    protected function lookup(Request $request): array
    {
        $token = (string) $request->bearerToken();
        abort_unless(preg_match('/^[a-zA-Z0-9_-]{32,256}$/D', $token), 401);
        $digest = hash('sha256', $token);
        $id = RelayNodeCredential::where('token_hash', $digest)->value('relay_node_id');
        abort_unless($id, 401);

        return [$id, $digest];
    }

    protected function authenticate(Request $request, int $id, string $digest, bool $lock): RelayNode
    {
        abort_if(DB::table('pending_server_restores')->exists(), 503);
        $query = RelayNode::query();
        $node = ($lock ? $query->lockForUpdate() : $query)->find($id);
        abort_unless($node && in_array($node->kind, ['managed', 'embedded'], true), 403);
        abort_if($node->kind === 'embedded' && ! config('idesk.embedded_hbbr'), 403);
        $credentials = $node->credential();
        $credential = ($lock ? $credentials->lockForUpdate() : $credentials)->first();
        abort_unless($credential && hash_equals($credential->token_hash, $digest), 401);
        abort_if($credential->revoked_at, 403);
        if (! $request->is('api/relay-node/register')) {
            abort_unless($credential->instance_uid &&
                hash_equals($credential->instance_uid, (string) $request->header('X-IDesk-Instance')), 409);
        }
        $node->setRelation('credential', $credential);
        $request->attributes->set('authenticated_relay', $node);

        return $node;
    }

    /** Lock and recheck the credential through the write so rotation cannot race a stale request. */
    public function handle(Request $request, Closure $next): Response
    {
        [$id, $digest] = $this->lookup($request);
        $bucket = 'relay-node:'.$id;
        if (RateLimiter::tooManyAttempts($bucket, 300)) {
            return response()->json(['error' => 'rate-limited'], 429, [
                'Retry-After' => RateLimiter::availableIn($bucket),
            ]);
        }
        RateLimiter::hit($bucket, 60);

        return DB::transaction(function () use ($request, $next, $digest, $id) {
            if (! $request->is('api/relay-node/relay-sessions')) {
                app(RelayPool::class)->lock();
            }
            $credential = $this->authenticate($request, $id, $digest, true)->credential;
            // Only a committed registration or a verified config ACK records use.
            if (! $request->is('api/relay-node/config', 'api/relay-node/register')) {
                $credential->last_used_at = now();
                $credential->save();
            }

            return $next($request);
        }, 3);
    }
}
