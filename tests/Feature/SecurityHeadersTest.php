<?php

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;

it('applies security headers to console, API and web client responses', function (string $url) {
    if ($url === '/webclient') {
        $this->actingAs(User::factory()->create());
    }
    $this->get($url)->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS_POLICY)
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; object-src 'none'; base-uri 'self'");
})->with(['/login', '/api/version', '/webclient-config/index.js', '/webclient']);

it('keeps share links unframeable even by a page on the same origin', function () {
    $this->get('/s')->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS_POLICY)
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});

it('uses the same browser restrictions on static files without blocking remote controls', function () {
    expect(SecurityHeaders::PERMISSIONS_POLICY)
        ->toContain('geolocation=()')
        ->not->toContain('microphone')
        ->not->toContain('clipboard')
        ->not->toContain('fullscreen');

    expect(file_get_contents(base_path('docker/nginx.conf.template')))
        ->toContain('"'.SecurityHeaders::PERMISSIONS_POLICY.'";')
        ->toContain('server_tokens off;');
});
