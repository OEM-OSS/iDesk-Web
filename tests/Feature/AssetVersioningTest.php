<?php

use App\Models\Role;
use App\Models\User;
use App\Services\ServerLink;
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

it('keys manual installs by contents and refreshes the browser bundle as one unit', function () {
    config(['idesk.build_sha' => null, 'idesk.build_version' => '1.2.3']);
    $original = public_path();
    $dir = sys_get_temp_dir().'/idesk-assets-'.bin2hex(random_bytes(8));
    mkdir($dir.'/rdclient', 0700, true);
    $this->app->usePublicPath($dir);
    $files = ['rdclient/app.js', 'rdclient/session.worker.js', 'rdclient/app.css'];
    try {
        foreach ($files as $file) {
            file_put_contents(public_path($file), $file);
        }
        $first = Asset::version($files[0]);
        expect($first)->toMatch('/^web-[0-9a-f]{16}$/');
        config(['idesk.build_version' => '9.9.9']);
        touch(public_path($files[1]), 1);
        expect(Asset::version($files[1]))->toBe($first);
        file_put_contents(public_path($files[1]), 'changed');
        touch(public_path($files[1]), 1);
        $next = Asset::version($files[0]);
        expect($next)->not->toBe($first);
        foreach ($files as $file) {
            expect(Asset::version($file))->toBe($next);
        }
    } finally {
        $this->app->usePublicPath($original);
        foreach ($files as $file) {
            if (is_file($dir.'/'.$file)) {
                unlink($dir.'/'.$file);
            }
        }
        rmdir($dir.'/rdclient');
        rmdir($dir);
    }
});

it('omits deployment identity from public, authenticated and read-only pages', function () {
    config([
        'idesk.build_version' => 'test-abcdef123456', 'idesk.build_channel' => 'private-channel',
        'idesk.api_version' => '1.24.4', 'idesk.build_sha' => null,
    ]);
    $this->get('/api/version')->assertContent('1.24.4');
    $this->get('/s')->assertOk()->assertDontSee('test-abcdef123456');
    $role = Role::create(['name' => 'Observer', 'permissions' => Role::normalizePermissions(['setting' => 'r', 'device' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    ServerLink::recordPull('private-agent/8.7.6');
    foreach (['/', '/diagnostics', '/webclient'] as $page) {
        $this->actingAs($viewer)->get($page)->assertOk()
            ->assertDontSee('test-abcdef123456')->assertDontSee('private-channel')
            ->assertDontSee('private-agent')->assertDontSee('id="rd-about"', false);
    }
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get('/diagnostics')->assertOk()
        ->assertDontSee('test-abcdef123456')->assertDontSee('private-channel')
        ->assertSee('private-agent');
    $this->actingAs($admin)->get('/webclient')->assertOk()->assertDontSee('test-abcdef123456');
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
