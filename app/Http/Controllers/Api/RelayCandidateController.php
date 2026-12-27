<?php

namespace App\Http\Controllers\Api;

use App\Services\RelayPool;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;

final class RelayCandidateController
{
    public function __invoke(Request $request, RelayPool $pool): JsonResponse
    {
        // No session/token middleware or database-backed cache on this discovery path.
        $limiter = new RateLimiter(Cache::store('relay_runtime'));
        $bucket = 'relay:discovery:'.hash('sha256', (string) $request->ip());
        if ($limiter->tooManyAttempts($bucket, 600)) {
            return response()->json(['error' => 'rate-limited'], 429, ['Retry-After' => 60]);
        }
        $limiter->hit($bucket, 60);

        $response = response()->json($pool->candidates());
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->isNotModified($request);

        return $response;
    }
}
