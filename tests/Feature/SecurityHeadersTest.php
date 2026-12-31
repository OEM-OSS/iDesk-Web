<?php

use App\Http\Middleware\SecurityHeaders;
use App\Models\Invitation;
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

it('returns a safe production 419 message without losing the HTTPS sign-in redirect', function () {
    $this->app['env'] = 'production';
    config(['session.secure' => true]);
    Route::post('/_expired', fn () => abort(419, 'private session details'));

    $this->post('https://localhost/_expired')->assertStatus(419)
        ->assertSee('419 Page Expired')->assertDontSee('private session details');
    $this->postJson('http://localhost/_expired')->assertStatus(419)
        ->assertExactJson(['message' => 'Page Expired']);
    $this->post('http://localhost/_expired')->assertRedirect(route('login'));
});

it('shows the localized invalid invitation notice only for a resolved invitation', function (string $locale) {
    $this->app['env'] = 'production';
    $inviter = User::factory()->admin()->create(['is_active' => false]);
    [, $token] = Invitation::issue(['email' => 'guest@example.test', 'username' => 'guest'], $inviter);
    $message = __('messages.invite_invalid', [], $locale);
    $headers = ['Accept-Language' => $locale];

    $this->get(route('invite.show', $token), $headers)->assertForbidden()
        ->assertSee($message)->assertDontSee($token);
    $this->getJson(route('invite.show', $token), $headers)->assertForbidden()
        ->assertExactJson(['message' => $message]);
    $this->get(route('invite.show', 'missing'), $headers)->assertNotFound()->assertDontSee($message);
})->with(['en', 'zh']);

it('only exposes the expected production invitation claim notice', function () {
    $this->app['env'] = 'production';
    $notice = __('messages.invite_used');
    $private = 'SQLSTATE /app/private.php token=secret';
    // A second ordinary request would resolve to 404. Model the 410 during the atomic claim.
    Route::post('/_claim', fn () => abort(410, $notice))->name('invite.accept');
    Route::get('/_denied', fn () => abort(403, $private))->name('invite.show');
    Route::get('/_other', fn () => abort(410, $notice));

    $this->post('/_claim')->assertStatus(410)->assertSee($notice);
    $this->postJson('/_claim')->assertStatus(410)->assertExactJson(['message' => $notice]);
    $this->getJson('/_denied')->assertForbidden()->assertExactJson(['message' => 'Forbidden']);
    $this->getJson('/_other')->assertStatus(410)->assertExactJson(['message' => 'Gone']);
});
