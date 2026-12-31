<?php

use App\Livewire\DeviceDetail;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use App\Services\DeviceTicket;
use App\Services\ServerLink;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    config(['idesk.server_secret' => 'test-only-device-ticket']);
});

it('upgrades existing rows and rolls back on the configured database', function () {
    // Isolate DDL from the suite transaction on both MySQL variants.
    $original = DB::getDefaultConnection();
    $name = 'device_ticket_upgrade';
    $config = config("database.connections.$original");
    $config['prefix'] = 'dt_'.bin2hex(random_bytes(4)).'_';
    $config['prefix_indexes'] = true;
    config(["database.connections.$name" => $config]);
    DB::setDefaultConnection($name);
    Schema::clearResolvedInstance('db.schema');
    try {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('rustdesk_id');
        });
        DB::table('devices')->insert(['rustdesk_id' => '123456789']);
        $migration = require database_path('migrations/2027_01_01_000002_add_device_credential_revision.php');
        $migration->up();
        $migration->up();
        expect((int) DB::table('devices')->value('credential_rev'))->toBe(1)
            ->and(Schema::hasTable('device_ticket_revocations'))->toBeTrue();
        DB::table('devices')->increment('credential_rev');
        expect((int) DB::table('devices')->value('credential_rev'))->toBe(2);
        $migration->down();
        expect(Schema::hasColumn('devices', 'credential_rev'))->toBeFalse()
            ->and(Schema::hasTable('device_ticket_revocations'))->toBeFalse()
            ->and(DB::table('devices')->value('rustdesk_id'))->toBe('123456789');
    } finally {
        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        try {
            $schema = DB::connection($name)->getSchemaBuilder();
            $schema->dropIfExists('device_ticket_revocations');
            $schema->dropIfExists('devices');
        } finally {
            DB::purge($name);
        }
    }
});

it('matches the binary RegisterPk UUID and exact Rust verifier test vector', function (string $raw, string $expected) {
    $this->travelTo(Carbon::createFromTimestamp(1800000000));
    $uuid = base64_encode($raw);
    $device = Device::create(['rustdesk_id' => '123456789', 'uuid' => $uuid, 'hostname' => 'pc']);
    $device->rotateRegistrationCredential();
    $device->rotateRegistrationCredential();

    $response = $this->postJson('/api/heartbeat', ['id' => '123456789', 'uuid' => $uuid, 'dt_exp' => 0])
        ->assertOk()->assertJsonPath('device_ticket_exp', 1800604800)
        ->assertJsonPath('device_ticket', $expected);
    [, $payload, $signature] = explode('.', $response->json('device_ticket'));
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
    expect($claims)->toBe(['v' => 1, 'id' => '123456789', 'u' => hash('sha256', $raw), 'rev' => 3, 'exp' => 1800604800])
        ->and(base64_decode(strtr($signature, '-_', '+/'), true))->toBe(
            hash_hmac('sha256', "idesk-device-ticket-v1\0".$payload, 'test-only-device-ticket', true)
        );
})->with([
    'binary' => [hex2bin('00ff80414243'), 'idt1.eyJ2IjoxLCJpZCI6IjEyMzQ1Njc4OSIsInUiOiJhNWM0ODdmNDE4MmUxZDYyMWZhMWE4OTY0NDNjMTliNjExOGNkN2VkNjBmOTJiN2U2ZDdjNzQxM2M5M2ZjNGEwIiwicmV2IjozLCJleHAiOjE4MDA2MDQ4MDB9.kU8X-Y4BJTVaIam_nHhfIm6rpgtgET-MpnLjJoIMlsc'],
    '32 bytes, padding and trailing NUL' => [str_repeat("\xff", 31)."\0", 'idt1.eyJ2IjoxLCJpZCI6IjEyMzQ1Njc4OSIsInUiOiI1MDZjMmQ2YzA4ZDEyYmVkODcxMDUxN2U4ZTA1YTBhM2MzNWQzMDAyMjM1ZTQwZDMxYjBiNmVkYzJiODRlZjYxIiwicmV2IjozLCJleHAiOjE4MDA2MDQ4MDB9.DFQdRfkbcRgOJQJ1xlrseOZF7eWPVQp_mVgbTbkmXcI'],
]);

it('renews on heartbeat only for a matching active device with less than two days left', function () {
    $this->freezeTime();
    $body = ['id' => '123456789', 'uuid' => base64_encode('machine')];
    $beat = fn (array $extra = []) => $this->postJson('/api/heartbeat', $extra + $body)->assertOk();
    $beat()->assertExactJson(['sysinfo' => 1]);
    $device = Device::create(['rustdesk_id' => $body['id'], 'uuid' => 'machine', 'hostname' => 'pc']);
    $beat(['uuid' => 'other'])->assertContent('{}');
    $now = now()->timestamp;
    $beat()->assertJsonStructure(['device_ticket'])->assertJsonPath('device_ticket_exp', $now + DeviceTicket::TTL);
    expect($device->refresh()->credential_rev)->toBe(1);
    $beat(['dt_exp' => $now + DeviceTicket::TTL])->assertContent('{}');
    $beat(['dt_exp' => (string) ($now + 172800)])->assertContent('{}');
    $beat(['dt_exp' => $now + 172799])->assertJsonStructure(['device_ticket', 'device_ticket_exp']);
    $device->update(['status' => Device::STATUS_PENDING]);
    $beat()->assertContent('{}');
    $device->update(['status' => Device::STATUS_ACTIVE]);
    config(['idesk.server_secret' => '']);
    $beat()->assertContent('{}');
    config(['idesk.server_secret' => 'test-only-device-ticket']);
    $device->delete();
    $beat()->assertContent('{}');
});

it('does not mint tickets for unsupported legacy device IDs', function () {
    $device = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'machine'])->refresh();
    foreach (['', str_repeat('a', 254), str_repeat('汉', 85)] as $id) {
        $device->rustdesk_id = $id;
        expect(DeviceTicket::issue($device, 'machine'))->toBe([]);
    }
});

it('binds the password login ticket to a current active device only', function () {
    $this->freezeTime();
    User::create(['username' => 'ticket-test', 'password' => 'secret-password', 'is_active' => true]);
    $login = ['username' => 'ticket-test', 'password' => 'secret-password', 'type' => 'account'];
    $device = ['id' => '123456789', 'uuid' => base64_encode('machine')];
    $this->postJson('/api/login', $login)->assertOk()->assertJsonStructure(['access_token'])
        ->assertJsonMissingPath('device_ticket');
    $this->postJson('/api/login', $login + $device)->assertOk()
        ->assertJsonStructure(['access_token', 'device_ticket'])
        ->assertJsonPath('device_ticket_exp', now()->timestamp + DeviceTicket::TTL);
    Device::sole()->update(['status' => Device::STATUS_PENDING]);
    $this->postJson('/api/login', $login + $device)->assertOk()->assertJsonMissingPath('device_ticket');
});

it('keeps the revocation floor through concurrent rotations, recycle, purge and early ID reuse', function () {
    $attrs = ['rustdesk_id' => '123456789', 'uuid' => 'one'];
    $device = Device::create($attrs);
    $stale = $device->fresh();
    $device->rotateRegistrationCredential();
    $stale->rotateRegistrationCredential();
    expect($device->refresh()->credential_rev)->toBe(3);
    $device->update(['uuid' => 'replacement']);
    expect($device->refresh()->credential_rev)->toBe(4);
    $device->delete();
    $policy = fn () => app(ServerLink::class)->policy();
    expect($policy()['allow'])->toBe([])
        ->and((array) $policy()['device_min_rev'])->toBe(['123456789' => 5]);
    $device->restore();
    expect($device->refresh()->credential_rev)->toBe(5);
    $device->forceDelete();
    expect((array) $policy()['device_min_rev'])->toBe(['123456789' => 6]);
    $new = Device::create($attrs);
    expect($new->refresh()->credential_rev)->toBe(6);
    $new->forceDelete();
    $this->travel(DeviceTicket::TTL + 31)->seconds();
    expect((array) $policy()['device_min_rev'])->toBe([]);
    $this->artisan('idesk:prune-invitations')->assertSuccessful();
    expect(DB::table('device_ticket_revocations')->count())->toBe(0);
});

it('observes the destination floor and retires the source when a device ID changes', function () {
    $previous = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'previous']);
    $previous->rotateRegistrationCredential();
    $previous->forceDelete();
    $device = Device::create(['rustdesk_id' => '987654321', 'uuid' => 'machine']);
    $device->update(['rustdesk_id' => '123456789']);

    expect($device->refresh()->credential_rev)->toBe(3)
        ->and(DeviceTicket::retainedRevision('987654321'))->toBeGreaterThan(1)
        ->and(DeviceTicket::issue($device, 'machine'))->toHaveKey('device_ticket');
});

it('requires an administrator for explicit rotation, even with device write access', function () {
    $role = Role::create(['name' => 'Operator', 'permissions' => Role::normalizePermissions(['device' => 'rw'])]);
    $operator = User::factory()->create(['role_id' => $role->id]);
    $device = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'machine', 'user_id' => $operator->id]);
    Livewire::actingAs($operator)->test(DeviceDetail::class, ['deviceId' => $device->id])
        ->assertDontSee(__('devices.rotate_credential'))->call('rotateRegistrationCredential')->assertForbidden();
    Livewire::actingAs(User::factory()->admin()->create())->test(DeviceDetail::class, ['deviceId' => $device->id])
        ->assertSee(__('devices.rotate_credential'))->call('rotateRegistrationCredential')->assertSee(__('devices.credential_rotated'));
    expect($device->refresh()->credential_rev)->toBe(2)
        ->and(ConsoleAudit::where('action', 'device.rotate-credential')->count())->toBe(1);
});
