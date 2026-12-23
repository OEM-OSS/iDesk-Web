<?php

use App\Models\User;
use App\Support\Asset;

/*
|--------------------------------------------------------------------------
| Versioned asset URLs
|--------------------------------------------------------------------------
| Our CSS/JS filenames never change. Without a version in the URL, a browser
| that cached them under an earlier release keeps serving those bytes against
| freshly upgraded HTML, forever. The result is a console with the theme half
| applied — Bootstrap loads, our overrides do not — so the accent reverts to
| Bootstrap blue and custom layouts collapse. It presents as a browser bug.
*/

it('separates static assets across two commits with the same API version', function () {
    config(['idesk.build_sha' => str_repeat('a', 40)]);
    $first = Asset::url('assets/css/idesk.css');
    expect($first)->toContain('assets/css/idesk.css?v=web-')->not->toContain('aaaaaaaaaaaa');
    config(['idesk.build_sha' => str_repeat('b', 40)]);
    expect(Asset::url('assets/css/idesk.css'))->not->toBe($first)->not->toContain('bbbbbbbbbbbb');
});

it('falls back to the file time for a manual install', function () {
    config(['idesk.build_sha' => null, 'idesk.build_version' => '1.2.3']);
    $path = 'assets/css/idesk.css';
    expect(Asset::version($path))->toBe('1.2.3-'.filemtime(public_path($path)));
});

it('uses the same commit for the main module, worker and stylesheet', function () {
    config(['idesk.build_sha' => str_repeat('a', 40)]);
    $version = Asset::version('rdclient/app.js');
    $this->actingAs(User::factory()->admin()->create())->get('/webclient')->assertOk()
        ->assertSee('/rdclient/app.js?v='.$version, false)
        ->assertSee('/rdclient/session.worker.js?v='.$version, false)
        ->assertSee('/rdclient/app.css?v='.$version, false)
        ->assertDontSee('aaaaaaaaaaaa', false);
});

it('serves the console stylesheet with a version query', function () {
    $this->actingAs(User::factory()->create())
        ->get('/devices')
        ->assertOk()
        ->assertSee('assets/css/idesk.css?v='.Asset::version('assets/css/idesk.css'), false);
});

it('versions the sign-in page assets too', function () {
    // The guest layout is a separate file and was the easier one to forget.
    $this->get('/login')
        ->assertOk()
        ->assertSee('assets/images/idesk-sm.svg', false)
        ->assertSee('rd-auth-brand-wordmark">iDesk</span>', false)
        ->assertDontSee('Corten<span>', false)
        ->assertSee('assets/css/idesk.css?v='.Asset::version('assets/css/idesk.css'), false);
});

it('leaves no first-party stylesheet unversioned in either layout', function () {
    foreach (['resources/views/layouts/app.blade.php', 'resources/views/layouts/guest.blade.php'] as $layout) {
        $src = file_get_contents(base_path($layout));
        expect($src)->not->toMatch("/asset\('assets\/css\//");
    }
});
