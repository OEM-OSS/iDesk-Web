<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted reverse proxies
    |--------------------------------------------------------------------------
    | Which peers may set X-Forwarded-* on the way in. Read here, in a config
    | file, rather than via env() at bootstrap: `php artisan config:cache` (run
    | by the Docker image on every start) stops loading .env
    | entirely, so an env() call outside a config file silently returns null and
    | a TRUSTED_PROXIES set in .env was quietly ignored. Config files are
    | evaluated while the cache is BUILT, so the value survives.
    |
    | Only loopback is trusted by default. List the actual addresses or CIDRs
    | of reverse proxies as seen by the application, including a Docker gateway
    | when it is the immediate peer. The container applies this same list to
    | the WebSocket bridge. A single * explicitly trusts any immediate peer.
    */

    'proxies' => \App\Support\TrustedProxies::addresses(env('TRUSTED_PROXIES')),

];
