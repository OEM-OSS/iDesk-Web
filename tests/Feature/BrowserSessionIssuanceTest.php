<?php

use App\Models\ApiToken;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** Select a nested component from the actual signed snapshots on a console page. */
function browserIssuerUpdate(string $url, string $property, string $method, array $updates): array
{
    $html = test()->get($url)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    foreach ($matches[1] as $encoded) {
        $snapshot = htmlspecialchars_decode($encoded, ENT_QUOTES | ENT_SUBSTITUTE);
        $data = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['data'];
        if (array_key_exists($property, $data)) {
            return [
                'snapshot' => $snapshot,
                'calls' => [['method' => $method, 'params' => []]],
                'updates' => $updates,
            ];
        }
    }

    throw new RuntimeException("Missing Livewire component with property {$property}");
}

it('checks a new administrator browser login on real token and share updates', function (string $state) {
    config(['idesk.share_links' => true]);
    $admin = User::create([
        'username' => 'first-admin', 'password' => 'first-password', 'is_admin' => true,
    ]);
    $device = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'issuer-device', 'hostname' => 'pc']);
    $version = $admin->browser_session_version;
    expect($version)->toBeString()->toHaveLength(32)
        ->and($admin->fresh()->browser_session_version)->toBe($version);

    $this->post('/login', ['username' => 'first-admin', 'password' => 'first-password'])
        ->assertRedirect(route('overview'))->assertSessionHas(User::BROWSER_SESSION, $version);
    $session = app('session')->driver();
    $this->withCookie($session->getName(), $session->getId());
    Auth::forgetGuards();
    $components = [
        browserIssuerUpdate(route('settings'), 'addBooks', 'save', [
            'name' => 'First token', 'permissions.device' => 'rw',
        ]),
        browserIssuerUpdate(route('devices.show', $device->id), 'deviceIdentity', 'create', [
            'label' => 'First share',
        ]),
    ];

    if ($state === 'stale') {
        $admin->fresh()->revokeBrowserSessions();
    }
    Auth::forgetGuards();
    $response = $this->withCredentials()->postJson(Livewire::getUpdateUri(), compact('components'), ['X-Livewire' => 'true']);
    if ($state === 'stale') {
        $response->assertRedirect(route('login'));
        $this->assertGuest();
        expect(ApiToken::count())->toBe(0)->and(DeviceShare::count())->toBe(0);
    } else {
        $response->assertOk();
        expect(ApiToken::sole()->user_id)->toEqual($admin->id)
            ->and(DeviceShare::sole()->device_id)->toEqual($device->id)
            ->and(DeviceShare::sole()->user_id)->toEqual($admin->id);
    }
})->with(['current', 'stale']);

it('rejects matching empty account and browser markers', function (?string $invalid) {
    $user = User::factory()->admin()->create();
    $user->forceFill(['browser_session_version' => $invalid])->save();
    Auth::guard('web')->login($user);
    $session = app('session')->driver();
    $session->save();
    Auth::forgetGuards();

    $this->withCookie($session->getName(), $session->getId())->get(route('overview'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
})->with([[null], ['']]);

it('backfills a different browser version per legacy account without disturbing valid sessions', function () {
    $legacy = User::factory()->count(2)->create();
    $kept = User::factory()->create(['remember_token' => 'valid-cookie']);
    DB::table('users')->whereIn('id', $legacy->modelKeys())->update([
        'browser_session_version' => null, 'remember_token' => 'old-cookie',
    ]);
    $migration = require database_path('migrations/2026_12_29_000001_backfill_browser_session_versions.php');
    $migration->up();
    $versions = $legacy->fresh()->pluck('browser_session_version')->all();
    expect($versions[0])->toHaveLength(32)
        ->and($versions[1])->toHaveLength(32)->not->toBe($versions[0])
        ->and($legacy->fresh()->pluck('remember_token')->all())->toBe([null, null])
        ->and($kept->fresh()->browser_session_version)->toBe($kept->browser_session_version)
        ->and($kept->fresh()->remember_token)->toBe('valid-cookie');
    $migration->up();
    expect($legacy->fresh()->pluck('browser_session_version')->all())->toBe($versions);
});
