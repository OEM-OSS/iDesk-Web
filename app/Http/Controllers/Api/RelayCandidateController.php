<?php

namespace App\Http\Controllers\Api;

use App\Services\RelayPool;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class RelayCandidateController
{
    public function __invoke(Request $request, RelayPool $pool): JsonResponse
    {
        // No session/token middleware or database-backed cache on this discovery path.
        $bucket = 'relay:discovery:'.hash('sha256', (string) $request->ip());
        try {
            $limiter = new RateLimiter(Cache::store('relay_runtime'));
            if ($limiter->tooManyAttempts($bucket, 600)) {
                return response()->json(['error' => 'rate-limited'], 429, ['Retry-After' => 60]);
            }
            $limiter->hit($bucket, 60);
        } catch (Throwable) {
            // Back off instead of exposing unthrottled pool queries during a cache outage.
            abort(503);
        }

        $response = response()->json($pool->candidates());
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->isNotModified($request);

        return $response;
    }
}
