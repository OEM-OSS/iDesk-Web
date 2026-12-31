<?php

use App\Models\Device;
use App\Models\Setting;
use App\Services\AppriseNotifications;
use App\Support\DeviceIntroductionLimit;

it('counts distinct unknown IDs across both sync routes and leaves registered devices online', function () {
    $this->freezeTime();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
    $known = ['id' => '100000001', 'uuid' => 'known', 'hostname' => 'registered'];
    $this->postJson('/api/heartbeat', $known)->assertExactJson(['sysinfo' => 1]);
    $this->postJson('/api/sysinfo', $known)->assertContent('SYSINFO_UPDATED');
    $this->travel(61)->seconds();

    for ($i = 1; $i <= DeviceIntroductionLimit::MAX_UNKNOWN; $i++) {
        $input = ['id' => (string) (200000000 + $i), 'uuid' => 'new'];
        $this->postJson('/api/heartbeat', $input)->assertOk()->assertExactJson(['sysinfo' => 1]);
        $this->postJson('/api/heartbeat', $input)->assertExactJson(['sysinfo' => 1]);
    }
    $extra = ['id' => '300000001', 'uuid' => 'extra'];
    $this->postJson('/api/sysinfo', $extra)->assertOk()->assertContent('{}');
    $this->postJson('/api/heartbeat', $extra)->assertOk()->assertContent('{}');
    expect(Device::count())->toBe(1);

    $this->postJson('/api/heartbeat', $known)->assertOk()->assertContent('{}');
    $this->postJson('/api/sysinfo', $known)->assertContent('SYSINFO_UPDATED');
    expect(Device::sole()->last_online_at->timestamp)->toBe(now()->timestamp);

    // The last admitted heartbeat can still take a free pending slot.
    Setting::put('require_device_approval', '1');
    $this->postJson('/api/heartbeat', $input)->assertExactJson(['sysinfo' => 1]);
    $this->postJson('/api/sysinfo', $input)->assertOk()->assertContent('SYSINFO_UPDATED');
    $this->assertDatabaseHas('devices', ['rustdesk_id' => $input['id'], 'status' => Device::STATUS_PENDING]);
    $this->postJson('/api/sysinfo', $extra)->assertOk()->assertContent('{}');
    $this->assertDatabaseMissing('devices', ['rustdesk_id' => $extra['id']]);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->postJson('/api/heartbeat', $extra)->assertExactJson(['sysinfo' => 1]);
    $this->travel(61)->seconds();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
        ->postJson('/api/heartbeat', $extra)->assertExactJson(['sysinfo' => 1]);
});

it('bounds pending registrations and notifications even without a preceding heartbeat', function () {
    $this->freezeTime();
    $ip = '192.0.2.3';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    Setting::put('require_device_approval', '1');
    $this->mock(AppriseNotifications::class)->shouldReceive('sendAfterResponse')
        ->with('device.pending_approval', Mockery::any(), Mockery::any(), Mockery::any(), Mockery::type(Device::class))
        ->times(DeviceIntroductionLimit::MAX_PENDING);

    for ($i = 1; $i < DeviceIntroductionLimit::MAX_PENDING; $i++) {
        $this->postJson('/api/sysinfo', ['id' => (string) (400000000 + $i), 'uuid' => 'pending-'.$i])
            ->assertOk()->assertContent('SYSINFO_UPDATED');
    }

    // Simulate a last-slot reservation whose database insert has not completed.
    $reserved = ['id' => '400000099', 'uuid' => 'reserved'];
    $this->postJson('/api/heartbeat', $reserved)->assertExactJson(['sysinfo' => 1]);
    expect(DeviceIntroductionLimit::allows($ip, $reserved['id'], true))->toBeTrue();

    $extra = ['id' => '500000001', 'uuid' => 'extra'];
    $this->postJson('/api/sysinfo', $extra)->assertOk()->assertContent('{}');
    $this->postJson('/api/heartbeat', $extra)->assertExactJson(['sysinfo' => 1]);
    $this->postJson('/api/sysinfo', $extra)->assertOk()->assertContent('{}');
    $this->postJson('/api/sysinfo', $reserved)->assertOk()->assertContent('SYSINFO_UPDATED');
    $this->assertDatabaseHas('devices', ['rustdesk_id' => $reserved['id'], 'status' => Device::STATUS_PENDING]);
    expect(Device::where('status', Device::STATUS_PENDING)->count())->toBe(DeviceIntroductionLimit::MAX_PENDING);
    $this->assertDatabaseMissing('devices', ['rustdesk_id' => $extra['id']]);

    Setting::put('require_device_approval', '0');
    $this->postJson('/api/sysinfo', $extra)->assertOk()->assertContent('SYSINFO_UPDATED');
    $this->assertDatabaseHas('devices', ['rustdesk_id' => $extra['id'], 'status' => Device::STATUS_ACTIVE]);
});
