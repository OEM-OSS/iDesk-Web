<?php

use App\Models\User;
use App\Support\UpdateChecker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

afterEach(fn () => Cache::forget('idesk.latest_release_tag'));

it('keeps update checks offline even with an old opt-in or a cached release', function (bool $enabled, bool $cached) {
    config(['idesk.update_check' => $enabled, 'idesk.build_version' => '1.0.0', 'idesk.build_channel' => 'release']);
    if ($cached) {
        Cache::put('idesk.latest_release_tag', 'v89.78.67', now()->addHour());
    }
    Http::fake();

    expect(UpdateChecker::enabled())->toBeFalse()
        ->and(UpdateChecker::latestVersion())->toBeNull()
        ->and(UpdateChecker::upgradeAvailable())->toBeNull()
        ->and(UpdateChecker::releaseNotesUrl('89.78.67'))->toBe('');
    Http::assertNothingSent();
})->with([
    'disabled' => [false, false],
    'enabled' => [true, false],
    'enabled with stale cache' => [true, true],
]);

it('keeps repository references out of the update checker', function () {
    expect(file_get_contents(app_path('Support/UpdateChecker.php')))->not->toMatch('~github\.com|OEM-OSS~i');
});

it('hides test image metadata and cached update notices without changing the protocol version', function () {
    $sha = str_repeat('a', 40);
    config([
        'idesk.build_version' => 'test-'.substr($sha, 0, 12),
        'idesk.build_channel' => 'test',
        'idesk.build_sha' => $sha,
        'idesk.update_check' => true,
        'idesk.released_at' => '2026-11-05',
    ]);
    Cache::put('idesk.latest_release_tag', 'v89.78.67', now()->addHour());
    Http::fake();

    $this->get('/api/version')->assertOk()->assertContent('1.24.4');
    $this->actingAs(User::factory()->admin()->create())->get('/')->assertOk()
        ->assertDontSee('test-aaaaaaaaaaaa')->assertDontSee('API 1.24.4')->assertDontSee($sha)
        ->assertDontSee('Released November 5, 2026')->assertDontSee('89.78.67')
        ->assertDontSee('Up-to-Date')->assertDontSee('Release check unavailable')
        ->assertDontSee('github.com', false)->assertDontSee('OEM-OSS', false);
    Http::assertNothingSent();
});
