<?php

use App\Models\ClientToken;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('sweeps short-lived credentials independently of disabled log retention with strict cutoffs', function () {
    $this->travelTo(now()->startOfSecond());
    $now = now()->toImmutable();
    $week = $now->subDays(7);
    Setting::put('log_retention_days', '0');
    config(['auth.passwords.users.expire' => 15]);
    $user = User::factory()->create();

    [$live, $plain] = ClientToken::issue($user);
    [$stale] = ClientToken::issue($user);
    [$boundary] = ClientToken::issue($user);
    [$indefinite] = ClientToken::issue($user);
    $stale->update(['expires_at' => $week->subSecond()]);
    $boundary->update(['expires_at' => $week]);
    $indefinite->update(['expires_at' => null]);

    foreach (['expired' => $now->subDay()->subSecond(), 'boundary' => $now->subDay(), 'live' => $now->addMinute()] as $code => $expires) {
        DB::table('oidc_auth_requests')->insert([
            'code' => $code, 'state' => $code, 'nonce' => 'nonce', 'verifier' => 'verifier',
            'expires_at' => $expires, 'client_token_id' => $code === 'expired' ? $live->id : null,
        ]);
    }
    foreach ([
        'expired' => [$week->subSecond(), null],
        'used' => [$now->addMinute(), $week->subSecond()],
        'boundary' => [$week, $week],
        'live' => [$now->addMinute(), null],
    ] as $name => [$expires, $used]) {
        DB::table('password_resets')->insert([
            'user_id' => $user->id, 'token_hash' => hash('sha256', $name),
            'used_at' => $used, 'expires_at' => $expires,
        ]);
    }
    foreach ([16, 15, 1] as $minutes) {
        DB::table('password_reset_tokens')->insert([
            'email' => "user{$minutes}@example.test", 'token' => hash('sha256', (string) $minutes),
            'created_at' => $now->subMinutes($minutes),
        ]);
    }
    foreach (['expired' => $now->subSecond(), 'live' => $now->addDay()] as $name => $expires) {
        DB::table('trusted_devices')->insert([
            'user_id' => $user->id, 'token_hash' => hash('sha256', $name), 'expires_at' => $expires,
        ]);
    }

    $this->artisan('idesk:prune-invitations')->assertSuccessful();
    $this->artisan('idesk:prune-invitations')->assertSuccessful();

    expect(DB::table('oidc_auth_requests')->orderBy('code')->pluck('code')->all())->toBe(['boundary', 'live'])
        ->and(DB::table('password_resets')->orderBy('id')->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'boundary'), hash('sha256', 'live')])
        ->and(DB::table('password_reset_tokens')->orderBy('created_at')->pluck('email')->all())
        ->toBe(['user15@example.test', 'user1@example.test'])
        ->and(DB::table('trusted_devices')->sole()->token_hash)->toBe(hash('sha256', 'live'))
        ->and(ClientToken::findValid($plain)?->id)->toBe($live->id)
        ->and($stale->fresh())->toBeNull()
        ->and($boundary->fresh())->not->toBeNull()
        ->and($indefinite->fresh())->not->toBeNull();
});

it('only removes ended guest sessions older than thirty days and keeps their share', function () {
    $this->travelTo(now()->startOfSecond());
    Setting::put('log_retention_days', '0');
    $device = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'share-test']);
    $share = DeviceShare::create([
        'device_id' => $device->id, 'user_id' => User::factory()->admin()->create()->id,
        'label' => 'Guest', 'token_hash' => DeviceShare::newToken()['hash'], 'expires_at' => now()->addHour(),
    ]);
    foreach ([31, 30, 1, null] as $days) {
        DB::table('device_share_sessions')->insert([
            'device_share_id' => $share->id, 'key_hash' => hash('sha256', (string) $days),
            'started_at' => now()->subDays(40), 'last_seen_at' => now()->subDays(35),
            'ended_at' => $days === null ? null : now()->subDays($days),
        ]);
    }
    $this->artisan('idesk:prune-invitations', ['--days' => 0])->assertSuccessful();
    expect($share->fresh())->not->toBeNull()
        ->and($share->sessions()->orderBy('id')->pluck('key_hash')->all())
        ->toBe([hash('sha256', '30'), hash('sha256', '1'), hash('sha256', '')]);
});

it('schedules the credential sweep separately from log pruning', function () {
    $sweep = collect(app(Schedule::class)->events())
        ->sole(fn ($event) => str_contains($event->command ?? '', 'idesk:prune-invitations'));
    expect($sweep->expression)->toBe('20 4 * * *');
});
