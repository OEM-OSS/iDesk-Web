<?php

use App\Models\AlarmLog;
use App\Models\ClientToken;
use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

it('shares the client password limit across addresses and account spellings, then expires it', function () {
    $this->freezeTime();
    User::factory()->create(['username' => 'Operator', 'password' => 'correct-password']);
    $valid = ['username' => 'Operator', 'password' => 'correct-password'];

    for ($i = 1; $i <= 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson('/api/login', [
            'username' => $i % 2 ? 'OPERATOR' : 'operator', 'password' => 'wrong',
        ])->assertOk()->assertExactJson(['error' => 'Wrong credentials']);
    }

    expect(AlarmLog::count())->toBe(0);
    foreach (['192.0.2.6', '192.0.2.7'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/login', $valid)
            ->assertOk()->assertExactJson(['error' => 'Too many attempts. Try again in 60 seconds.']);
    }
    $alarm = AlarmLog::sole();
    expect($alarm->typ)->toBe(AlarmLog::TYP_BRUTE_FORCE)
        ->and($alarm->infoPairs()['step'])->toBe('client-password')
        ->and($alarm->infoPairs()['ip'])->toBe('192.0.2.6')
        ->and(LoginLog::where('successful', false)->count())->toBe(5)
        ->and(ClientToken::count())->toBe(0);

    $this->travel(61)->seconds();
    $this->postJson('/api/login', $valid)->assertOk()->assertJsonPath('type', 'access_token');
});

it('resets only the successful account and leaves the IP budget in force', function () {
    User::factory()->create(['username' => 'operator', 'password' => 'correct-password']);
    $wrong = ['username' => 'operator', 'password' => 'wrong'];
    $valid = ['username' => 'operator', 'password' => 'correct-password'];
    for ($round = 0; $round < 2; $round++) {
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', $wrong)->assertExactJson(['error' => 'Wrong credentials']);
        }
        $this->postJson('/api/login', $valid)->assertJsonPath('type', 'access_token');
    }

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/login', ['username' => 'other-'.$i, 'password' => 'wrong'])
            ->assertOk()->assertExactJson(['error' => 'Wrong credentials']);
    }
    $this->postJson('/api/login', $valid)->assertStatus(429);
});

it('returns the same client password limit for unknown and disabled accounts', function () {
    $this->freezeTime();
    User::factory()->create(['username' => 'disabled', 'is_active' => false]);
    foreach (['missing', 'disabled'] as $name) {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['username' => $name, 'password' => 'wrong'])
                ->assertOk()->assertExactJson(['error' => 'Wrong credentials']);
        }
        $this->postJson('/api/login', ['username' => strtoupper($name), 'password' => 'wrong'])
            ->assertOk()->assertExactJson(['error' => 'Too many attempts. Try again in 60 seconds.']);
    }
    expect(ClientToken::count())->toBe(0);
});

it('does not issue a token while another client password check holds the account lock', function () {
    $user = User::factory()->create(['username' => 'operator', 'password' => 'correct-password']);
    $valid = ['username' => 'operator', 'password' => 'correct-password'];
    $lock = Cache::lock('check:client-password:id:'.$user->id, 10);
    expect($lock->get())->toBeTrue();
    try {
        $this->postJson('/api/login', $valid)->assertOk()->assertJsonStructure(['error']);
        expect(ClientToken::count())->toBe(0);
    } finally {
        $lock->release();
    }
    $this->postJson('/api/login', $valid)->assertOk()->assertJsonPath('type', 'access_token');
});
