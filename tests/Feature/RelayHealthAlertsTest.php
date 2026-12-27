<?php

use App\Models\ConsoleAudit;
use App\Models\NotificationDelivery;
use App\Models\RelayNode;
use App\Models\Setting;
use App\Services\AppriseNotifications;
use App\Services\RelayAlerts;
use App\Services\RelayNodeManager;
use App\Services\RelayPool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    Setting::put(RelayPool::VERSION, '123');
    Setting::put(RelayPool::MANAGED, '1');
    Setting::put('relay_runtime_epoch', 'test');
    $this->relay = RelayNode::create(['name' => 'B', 'kind' => 'legacy', 'advertise_host' => 'b.example'])->refresh();
    $this->alerts = app(RelayAlerts::class);
    $this->pool = app(RelayPool::class);
    $this->normal = ['tcp' => '1', 'heartbeat' => 'fresh', 'load_band' => 'normal', 'wss' => 'ok', 'drain' => 'off'];
    $this->failed = ['tcp' => '0', 'heartbeat' => 'timeout', 'load_band' => 'high', 'wss' => 'down', 'drain' => 'off'];
});

function relayProbeReport(string $result, bool $joint = false): void
{
    $pool = app(RelayPool::class);
    $pool->acknowledge(Request::create('/api/server/policy', 'GET', server: [
        'HTTP_X_IDESK_RELAY_APPLIED_VERSION' => '123',
        'HTTP_X_IDESK_RELAY_PROBE_VERSION' => '123',
        'HTTP_X_IDESK_RELAY_PROBE_RESULT' => $result,
        'HTTP_X_IDESK_RELAY_PROBE_DEGRADED' => $joint ? '1' : '0',
    ]), $pool->published());
}

function relayApprise(int $status): void
{
    Http::fake(['*' => Http::response([], $status)]);
    Setting::put('apprise_enabled', '1');
    Setting::put('apprise_endpoint', Crypt::encryptString('https://apprise.example.test'));
    Setting::put('apprise_delivery_mode', 'config');
    Setting::put('apprise_config_key', Crypt::encryptString('relay-alerts'));
    Setting::put('apprise_cooldown_minutes', '15');
    Setting::put('apprise_event_relay_offline', '1');
}

it('audits independent health edges once and ignores an inconclusive sample', function () {
    $summary = $this->pool->summary();
    $unknown = ['tcp' => '?', 'heartbeat' => 'delayed', 'load_band' => 'unknown', 'wss' => 'unknown'];
    foreach ([$this->normal, $this->failed, $unknown, $this->failed, $this->normal] as $state) {
        $this->alerts->observe($this->relay, $summary, $state, false);
    }
    $actions = ConsoleAudit::where('target_type', 'relay_node')->where('target_id', (string) $this->relay->id)
        ->where('username', 'system')->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe([
        'relay.offline', 'relay.heartbeat_timeout', 'relay.high_load', 'relay.wss_down',
        'relay.online', 'relay.heartbeat_recovered', 'relay.load_recovered', 'relay.wss_recovered',
    ])->and(NotificationDelivery::count())->toBe(0);
});

it('suppresses maintenance alarms and records each confirmed drain once', function () {
    $summary = $this->pool->summary();
    $this->relay->draining = true;
    foreach (['pending', 'unknown', 'drained', 'drained'] as $drain) {
        $this->alerts->observe($this->relay, $summary, ['drain' => $drain] + $this->failed, false);
    }
    expect(ConsoleAudit::sole()->action)->toBe('relay.drain_completed');
});

it('coalesces joint failures through the grace period and preserves brief outages in the pool audit', function () {
    RelayNode::create(['name' => 'C', 'kind' => 'legacy', 'advertise_host' => 'c.example']);
    foreach ([['??', false], ['11', false], ['??', true], ['00', false], ['11', false]] as [$bits, $joint]) {
        relayProbeReport($bits, $joint);
        $this->artisan('idesk:check-relay-health')->assertSuccessful();
    }
    relayProbeReport('??', true);
    relayProbeReport('11');
    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    expect(ConsoleAudit::where('target_type', 'relay_pool')->orderBy('id')->pluck('action')->all())->toBe([
        'relay.probe_degraded', 'relay.probe_recovered', 'relay.probe_degraded', 'relay.probe_recovered',
    ])->and(ConsoleAudit::where('target_type', 'relay_node')->count())->toBe(0);
});

it('keeps scheduled Apprise cooldown and retry lookup consistent across node UID casing', function () {
    relayApprise(200);
    Setting::put('apprise_event_relay_online', '1');
    // Simulate a legacy row without the lowercase normalization performed on model save.
    $uid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    RelayNode::whereKey($this->relay->id)->update(['node_uid' => strtoupper($uid)]);
    foreach (['1', '0', '0', '1', '0'] as $i => $bits) {
        relayProbeReport($bits);
        $this->artisan('idesk:check-relay-health')->assertSuccessful();
        if ($i === 1) {
            expect($this->alerts->current(NotificationDelivery::sole()))->toBeTrue();
            $this->relay->update(['node_uid' => $uid]);
        }
    }
    expect(ConsoleAudit::orderBy('id')->pluck('action')->all())->toBe(['relay.offline', 'relay.online', 'relay.offline'])
        ->and(NotificationDelivery::orderBy('id')->pluck('event')->all())->toBe(['relay.offline', 'relay.online'])
        ->and(NotificationDelivery::first()->subject)->toStartWith('relay:'.$this->relay->node_uid.':');
    Http::assertSentCount(2);
});

it('drops stale retries even with recovery notifications disabled', function (string $change) {
    relayApprise(503);
    relayProbeReport('0');
    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    $delivery = NotificationDelivery::sole();
    expect($delivery->retryPending())->toBeTrue()
        ->and($this->alerts->current($delivery))->toBeTrue();
    $this->travel(65)->seconds();
    if ($change === 'restore') {
        Setting::put('relay_runtime_epoch', 'restored');
    } elseif ($change === 'deleted') {
        $this->relay->delete();
    } elseif ($change === 'disabled') {
        $this->relay->update(['enabled' => false]);
    }
    relayProbeReport($change === 'recovery' ? '1' : '0');
    app(AppriseNotifications::class)->forScheduler()->retryDue();
    expect($delivery->refresh()->status)->toBe(NotificationDelivery::STATUS_SUPERSEDED)
        ->and($delivery->body)->toBeNull();
    Http::assertSentCount(1);
})->with(['recovery', 'deleted', 'disabled', 'restore']);

it('invalidates queued relay alerts on boot, generation or revocation changes', function (string $change) {
    config(['idesk.public_key' => base64_encode(str_repeat('X', 32))]);
    $this->relay->update([
        'kind' => 'managed', 'applied_version' => 1, 'key_fingerprint' => RelayNodeManager::fingerprint(),
    ]);
    $this->relay->credential()->create([
        'instance_uid' => (string) Str::uuid(), 'boot_id' => (string) Str::uuid(),
        'token_prefix' => 'test', 'token_hash' => hash('sha256', Str::random(48)), 'issued_at' => now(),
    ]);
    relayApprise(503);
    relayProbeReport('0');
    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    $delivery = NotificationDelivery::sole();
    expect($this->alerts->current($delivery))->toBeTrue();
    $this->relay->credential->update([$change => match ($change) {
        'boot_id' => (string) Str::uuid(), 'generation' => 2, 'revoked_at' => now(),
    }]);
    expect($this->alerts->current($delivery))->toBeFalse();
})->with(['boot_id', 'generation', 'revoked_at']);
