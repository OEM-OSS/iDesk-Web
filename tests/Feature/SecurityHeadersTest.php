<?php

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('applies security headers to console, API and web client responses', function (string $url) {
    config(['idesk.webclient_url' => 'https://client.example.test']);
    if ($url === '/webclient') {
        $this->actingAs(User::factory()->create());
    }
    $this->get($url)->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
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

it('keeps session pages out of caches and stages a stricter policy only when enabled', function () {
    config(['idesk.csp_report_only' => false]);
    $page = $this->get('/login')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
    expect($page->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    config(['idesk.csp_report_only' => true]);
    $this->get('/s')->assertHeader('Content-Security-Policy-Report-Only')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});

it('keeps production HTML and JSON errors generic even with debugging enabled', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => true]);
    $sensitive = 'SQLSTATE /app/vendor/private.php token=secret';
    Route::get('/_failure', fn () => throw new RuntimeException($sensitive));
    Route::get('/api/_throttle', fn () => abort(429, $sensitive, ['Retry-After' => 12]));

    $this->get('/_failure')->assertStatus(500)->assertDontSee($sensitive)->assertDontSee('Laravel');
    $this->getJson('/_failure')->assertStatus(500)->assertExactJson(['message' => 'Internal Server Error']);
    $this->get('/api/_throttle')->assertStatus(429)->assertHeader('Retry-After', '12')
        ->assertExactJson(['message' => 'Too Many Requests']);
    $this->get('/up')->assertNotFound()->assertDontSee('Laravel');
});
