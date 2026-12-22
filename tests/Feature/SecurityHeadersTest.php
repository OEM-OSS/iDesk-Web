<?php

use App\Models\User;

it('applies security headers to console, API and web client responses', function (string $url) {
    if ($url === '/webclient') {
        $this->actingAs(User::factory()->create());
    }
    $this->get($url)->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; object-src 'none'; base-uri 'self'");
})->with(['/login', '/api/version', '/webclient-config/index.js', '/webclient']);

it('keeps share links unframeable even by a page on the same origin', function () {
    $this->get('/s')->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});
