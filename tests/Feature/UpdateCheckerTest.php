<?php

use App\Models\User;
use App\Support\UpdateChecker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

afterEach(fn () => Cache::forget('idesk.latest_release_tag'));

it('leaves update checks off on a fresh install', function () {
    Http::fake();
    expect(UpdateChecker::enabled())->toBeFalse()
        ->and(UpdateChecker::latestVersion())->toBeNull()
        ->and(UpdateChecker::releaseNotesUrl('1.0.0'))->toBe('https://github.com/OEM-OSS/iDesk-Web/releases');
    Http::assertNothingSent();
});

it('reads the latest iDesk Web release once and links the exact published tag', function (string $tag) {
    config(['idesk.update_check' => true, 'idesk.build_version' => '1.0.0']);
    Http::fake([
        'https://api.github.com/repos/OEM-OSS/iDesk-Web/releases/latest' => Http::response([
            'tag_name' => $tag, 'draft' => false, 'prerelease' => false,
        ]),
        '*' => Http::response([], 404),
    ]);

    expect(UpdateChecker::upgradeAvailable())->toBe('1.2.3')
        ->and(UpdateChecker::releaseNotesUrl('1.2.3'))->toBe('https://github.com/OEM-OSS/iDesk-Web/releases/tag/'.$tag)
        ->and(UpdateChecker::releaseNotesUrl('1.0.0'))->toBe('https://github.com/OEM-OSS/iDesk-Web/releases');
    Http::assertSentCount(1);
})->with(['v1.2.3', '1.2.3']);

it('identifies a test image without comparing it to stable releases or changing the API', function () {
    $sha = str_repeat('a', 40);
    config([
        'idesk.api_version' => '1.24.2',
        'idesk.build_version' => 'test-'.substr($sha, 0, 12),
        'idesk.build_channel' => 'test',
        'idesk.build_sha' => $sha,
        'idesk.update_check' => true,
    ]);
    Http::fake();

    $this->get('/api/version')->assertOk()->assertContent('1.24.2');
    $this->actingAs(User::factory()->admin()->create())->get('/')->assertOk()
        ->assertSee('Version test-aaaaaaaaaaaa')->assertSee('API 1.24.2 · test')->assertDontSee($sha)
        ->assertDontSee('Released December 19, 2026')->assertDontSee('Up-to-Date')
        ->assertDontSee('Release notes for vtest-');
    Http::assertNothingSent();
});

it('keeps a numeric prerelease separate from stable release checks', function () {
    config([
        'idesk.build_version' => '1.24.3',
        'idesk.build_channel' => 'prerelease',
        'idesk.update_check' => true,
    ]);
    Http::fake();

    expect(UpdateChecker::enabled())->toBeFalse()
        ->and(UpdateChecker::latestVersion())->toBeNull();
    Http::assertNothingSent();
});

it('ignores draft, prerelease and invalid tags', function (array $release) {
    config(['idesk.update_check' => true]);
    Http::fake(['*' => Http::response($release)]);

    expect(UpdateChecker::latestVersion())->toBeNull();
})->with([
    [['tag_name' => 'v1.2.3', 'draft' => true]],
    [['tag_name' => '1.2.3', 'prerelease' => true]],
    [['tag_name' => 'v1.2.3-rc.1']],
    [['tag_name' => '../invalid']],
]);

it('reports an upgrade when GitHub has a newer version', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.1']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    expect(UpdateChecker::upgradeAvailable())->toBe('0.8.2');
});

it('reports no upgrade when versions match', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.2']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    expect(UpdateChecker::upgradeAvailable())->toBeNull();
});

it('reports no upgrade when running ahead of GitHub', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.9.0']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    expect(UpdateChecker::upgradeAvailable())->toBeNull();
});

it('reports no upgrade when the check has no data', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.1']);
    Http::fake(['*' => Http::response([], 503)]);
    expect(UpdateChecker::upgradeAvailable())->toBeNull()
        ->and(UpdateChecker::releaseNotesUrl('0.8.1'))->toBe('https://github.com/OEM-OSS/iDesk-Web/releases');
    Http::assertSentCount(1);
});

it('shows the update badge once, in the sidebar, for admins only', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.1']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    $html = $this->actingAs(User::factory()->admin()->create())
        ->get('/')->assertOk()->getContent();

    // Both notices are plain text. The release source stays server-side.
    expect(substr_count($html, 'Latest v0.8.2'))->toBe(1)
        ->and($html)->not->toContain('github.com')
        ->and($html)->not->toContain('Update available')
        ->and($html)->not->toContain('Up-to-Date');

    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());
    $this->actingAs(User::factory()->create())
        ->get('/')->assertDontSee('Latest v0.8.2');
});

it('makes no request and reports nothing when the update check is off (#89)', function () {
    config(['idesk.update_check' => false, 'idesk.build_version' => '0.8.1']);
    // A cached newer version must not surface either.
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());
    Http::fake();

    expect(UpdateChecker::enabled())->toBeFalse()
        ->and(UpdateChecker::latestVersion())->toBeNull()
        ->and(UpdateChecker::upgradeAvailable())->toBeNull();

    Http::assertNothingSent();
});

it('hides the badge and the release status line when the update check is off (#89)', function () {
    config(['idesk.update_check' => false, 'idesk.build_version' => '0.8.1']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    $this->actingAs(User::factory()->admin()->create())
        ->get('/')->assertOk()
        ->assertDontSee('Latest v0.8.2')
        ->assertDontSee('Update available')
        ->assertDontSee('Up-to-Date')
        ->assertDontSee('Release check unavailable')
        ->assertSee('v0.8.1');
});

it('shows the release status line when the update check is on', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.2']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    $this->actingAs(User::factory()->admin()->create())
        ->get('/')->assertOk()->assertSee('Up-to-Date');
});

it('shows the About dialog with version, release date and status', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.2', 'idesk.released_at' => '2026-11-05']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    $html = $this->actingAs(User::factory()->admin()->create())
        ->get('/')->assertOk()->getContent();

    expect($html)->toContain('id="rd-about"')
        ->and($html)->toContain('data-bs-target="#rd-about"')
        ->and($html)->toContain('Version 0.8.2')
        ->and($html)->toContain('Released November 5, 2026')
        ->and($html)->not->toContain('Release notes for')
        ->and($html)->not->toContain('github.com')
        ->and($html)->not->toContain('Marc Pope')
        ->and($html)->not->toContain('CortenDesk')
        ->and($html)->not->toContain('AGPL-3.0')
        ->and($html)->not->toContain('A new version is available');
});

it('says a new version is available in the About dialog', function () {
    config(['idesk.update_check' => true, 'idesk.build_version' => '0.8.1']);
    Cache::put('idesk.latest_release_tag', 'v0.8.2', now()->addHour());

    $this->actingAs(User::factory()->admin()->create())
        ->get('/')->assertOk()
        ->assertSee('A new version is available: v0.8.2')
        ->assertDontSee('Release notes for')->assertDontSee('github.com', false);
});

it('leaves the About dialog out for users without settings access', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')->assertOk()->assertDontSee('id="rd-about"', false);
});
