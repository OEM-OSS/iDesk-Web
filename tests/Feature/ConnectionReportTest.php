<?php

use App\Livewire\ConnectionReport;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\SessionTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Connection report (PR #173, by @Liaders): time between who connected and
 * what they reached, clipped to the period, with overlaps merged per operator.
 */

beforeEach(function () {
    $this->travelTo('2026-11-15 12:00:00');

    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->create(['username' => 'operator']);
    $this->customer = DeviceGroup::create(['name' => 'Customer']);
    $this->other = DeviceGroup::create(['name' => 'Other']);
    $this->team = UserGroup::create(['name' => 'Team']);
    $this->operator->groups()->attach($this->team);

    Device::withoutEvents(function () {
        foreach ([
            ['source1', null, $this->operator->id],
            ['source2', null, $this->operator->id],
            ['target', $this->customer->id, null],
            ['hidden', $this->other->id, null],
        ] as [$id, $group, $owner]) {
            Device::create(['rustdesk_id' => $id, 'uuid' => $id, 'device_group_id' => $group, 'user_id' => $owner, 'status' => 'active']);
        }
    });

    foreach ([
        ['source1', 'target', '2026-10-31 23:30:00', '2026-11-01 01:00:00'], // 1h in November
        ['source2', 'target', '2026-11-01 00:30:00', '2026-11-01 02:00:00'], // overlaps the first
        ['source1', 'target', '2026-11-30 23:00:00', '2026-12-01 01:00:00'], // 1h in November
        ['source1', 'target', '2026-11-02 00:00:00', null],                  // still open
        ['source1', 'target', '2026-10-31 23:00:00', '2026-11-01 00:00:00'], // ends as November starts
        ['source1', 'hidden', '2026-11-01 00:00:00', '2026-11-01 03:00:00'], // another group
    ] as [$from, $to, $start, $end]) {
        reportRow($from, $to, $start, $end);
    }
});

function reportRow(string $from, string $to, string $start, ?string $end): AuditConnection
{
    $row = new AuditConnection(['from_peer' => $from, 'rustdesk_id' => $to, 'closed_at' => $end]);
    $row->created_at = $start;
    $row->save();

    return $row;
}

function connectionReport(User $user, array $set = []): Testable
{
    $test = Livewire::actingAs($user)->test(ConnectionReport::class)
        ->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30');
    foreach ($set as $key => $value) {
        $test->set($key, $value);
    }

    return $test;
}

it('merges overlapping intervals per operator', function () {
    $time = new SessionTime;
    expect($time->add('a', 0, 15))->toBe(15)
        ->and($time->add('b', 0, 5))->toBe(5)
        ->and($time->add('a', 2, 5))->toBe(0)
        ->and($time->add('a', 10, 20))->toBe(5)
        ->and($time->add('a', 20, 30))->toBe(10)
        ->and(SessionTime::format(360001))->toBe('100:00:01');
});

it('merges times by start rather than insert order and includes unknown sources after clearing filters', function () {
    reportRow('source2', 'target', '2026-11-01 00:20:00', '2026-11-01 01:20:00');
    reportRow('unknown', 'target', '2026-11-01 00:20:00', '2026-11-01 01:20:00');
    $r = connectionReport($this->admin, [
        'target' => ['rustdesk_id' => 'target'],
        'source' => ['rustdesk_id' => null],
    ]);

    expect($r->viewData('count'))->toBe(6)
        ->and($r->viewData('total'))->toBe(19800)
        ->and($r->viewData('unique'))->toBe(14400);
});

it('clips sessions to the period, counts open ones apart and merges overlaps', function () {
    $r = connectionReport($this->admin, ['target' => ['device_group_id' => (string) $this->customer->id]]);

    expect($r->viewData('count'))->toBe(4)
        ->and($r->viewData('active'))->toBe(1)
        ->and($r->viewData('total'))->toBe(12600)
        ->and($r->viewData('unique'))->toBe(10800)
        ->and($r->viewData('breakdown'))->toHaveCount(1)
        ->and($r->viewData('operators'))->toHaveCount(1);
});

it('keeps summary and detail consistent when another connection closes a session during the scan', function (string $output) {
    $component = connectionReport($this->admin)->instance();
    // The normal fixtures live in the test transaction. Use two independent
    // connections to isolated tables so the concurrent close really commits.
    $default = DB::getDefaultConnection();
    $config = config("database.connections.$default");
    $config['prefix'] = 'report_'.bin2hex(random_bytes(6)).'_';
    $file = null;
    if ($config['driver'] === 'sqlite') {
        $config['database'] = $file = tempnam(sys_get_temp_dir(), 'report-db-');
    }
    config(['database.connections.report_reader' => $config, 'database.connections.report_writer' => $config]);
    DB::setDefaultConnection('report_reader');
    $db = DB::connection();
    $schema = $db->getSchemaBuilder();
    try {
        if ($file !== null) {
            $db->statement('PRAGMA journal_mode=WAL');
        } else {
            // Do not let the MySQL/MariaDB default mask a missing isolation override.
            $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $schema->create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('rustdesk_id');
            $table->string('status');
            $table->string('alias')->nullable();
            $table->string('hostname')->nullable();
            $table->unsignedBigInteger('device_group_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->softDeletes();
        });
        $schema->create('audit_connections', function (Blueprint $table) {
            $table->id();
            $table->string('rustdesk_id');
            $table->string('from_peer');
            $table->string('from_name')->nullable();
            $table->integer('conn_type')->default(0);
            $table->string('note');
            $table->dateTime('created_at');
            $table->dateTime('closed_at')->nullable();
        });
        $db->table('devices')->insert(['rustdesk_id' => 'target', 'status' => 'active']);
        $db->table('audit_connections')->insert([
            'rustdesk_id' => 'target', 'from_peer' => 'source1',
            'created_at' => '2026-11-01 12:00:00', 'note' => 'Before close',
        ]);
        $changed = false;
        AuditConnection::retrieved(function (AuditConnection $row) use (&$changed) {
            if (! $changed && $row->getConnection()->getName() === 'report_reader') {
                $changed = true;
                DB::connection('report_writer')->table('audit_connections')->where('rustdesk_id', 'target')->update([
                    'closed_at' => '2026-11-01 12:05:00', 'note' => 'After close',
                ]);
            }
        });

        if ($output === 'page') {
            $data = $component->render()->getData();
            expect($data['active'])->toBe(1)->and($data['total'])->toBe(0)
                ->and($data['rows']->total())->toBe(1)->and($data['rows']->first()->closed_at)->toBeNull();
        } else {
            $path = tempnam(sys_get_temp_dir(), 'report-');
            $response = $component->exportXlsx();
            ob_start();
            $response->sendContent();
            file_put_contents($path, ob_get_clean());
            $zip = new ZipArchive;
            expect($zip->open($path))->toBeTrue();
            $summary = $zip->getFromName('xl/worksheets/sheet1.xml');
            $strings = $zip->getFromName('xl/sharedStrings.xml');
            $zip->close();
            unlink($path);
            expect($summary)->toMatch('/\br="B8"[^>]*>\s*<v>1<\/v>/')
                ->and($strings)->toContain('Before close')->not->toContain('After close');
        }
        expect($changed)->toBeTrue()
            ->and($db->table('audit_connections')->value('closed_at'))->toBe('2026-11-01 12:05:00');
    } finally {
        DB::setDefaultConnection($default);
        $schema->dropIfExists('audit_connections');
        $schema->dropIfExists('devices');
        DB::purge('report_writer');
        DB::purge('report_reader');
        if ($file !== null) {
            unlink($file);
        }
    }
})->with(['page', 'xlsx']);

it('filters both sides by owner, user group and device', function () {
    $target = ['device_group_id' => (string) $this->customer->id];

    expect(connectionReport($this->admin, ['target' => $target, 'source' => ['user_group_id' => (string) $this->team->id]])->viewData('count'))->toBe(4)
        ->and(connectionReport($this->admin, ['target' => $target, 'source' => ['rustdesk_id' => 'source2']])->viewData('count'))->toBe(1)
        ->and(connectionReport($this->admin, ['target' => $target, 'source' => ['user_id' => (string) $this->admin->id]])->viewData('count'))->toBe(0)
        ->and(connectionReport($this->admin, ['target' => ['user_group_id' => (string) $this->team->id]])->viewData('count'))->toBe(0);
});

it('leaves out attempts that never logged in, like the Overview', function () {
    reportRow('', 'target', '2026-11-03 10:00:00', '2026-11-03 10:01:00');
    tap(reportRow('x', 'target', '2026-11-03 11:00:00', '2026-11-03 11:01:00'), fn ($r) => $r->forceFill(['from_peer' => null])->save());

    $r = connectionReport($this->admin, ['target' => ['device_group_id' => (string) $this->customer->id]]);

    expect($r->viewData('count'))->toBe(4)->and($r->viewData('total'))->toBe(12600);
});

it('rejects a period that ends before it starts', function () {
    connectionReport($this->admin)->set('dateTo', '2026-10-01')->assertHasErrors('dateTo');
});

it('exports the sessions as CSV', function () {
    AuditConnection::query()->orderBy('id')->first()->update(['from_name' => '=1+1']);
    $r = connectionReport($this->admin)->call('export')->assertFileDownloaded('connection-report.csv');
    $csv = base64_decode($r->effects['download']['content']);

    // Header plus every session that overlaps November, the open one included.
    expect(substr_count($csv, "\n"))->toBe(6)->and($csv)->toContain('Seconds in period')->toContain("'=1+1");
});

it('exports an Excel workbook with client text kept literal', function () {
    AuditConnection::query()->orderBy('id')->first()->update(['note' => '<f>1+1</f>', 'from_name' => '=1+1']);

    $r = connectionReport($this->admin)->call('exportXlsx')->assertFileDownloaded('connection-report.xlsx');
    $path = tempnam(sys_get_temp_dir(), 'report-');
    file_put_contents($path, base64_decode($r->effects['download']['content']));
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    $book = $zip->getFromName('xl/workbook.xml');
    foreach (['Summary', 'Target groups', 'Operators', 'Sessions'] as $sheet) {
        expect($book)->toContain('name="'.$sheet.'"');
    }
    $sessions = $zip->getFromName('xl/worksheets/sheet4.xml');
    expect(substr_count($sessions, '<row '))->toBe(6)
        ->and($sessions)->not->toContain('<f>')
        ->and($zip->getFromName('xl/sharedStrings.xml'))->toContain('&lt;f&gt;1+1&lt;/f&gt;')->toContain('=1+1')
        ->and($zip->getFromName('xl/styles.xml'))->toContain('[h]:mm:ss');

    $zip->close();
    unlink($path);
});

it('shows a delegated reader only the targets they can see', function () {
    $role = Role::create(['name' => 'Auditor', 'permissions' => Role::normalizePermissions(['audit' => 'r'])]);
    $this->operator->update(['role_id' => $role->id]);
    Device::withoutEvents(fn () => Device::where('rustdesk_id', 'target')->update(['user_id' => $this->operator->id]));
    $reader = $this->operator->fresh();

    expect(connectionReport($reader)->viewData('count'))->toBe(4)
        ->and(connectionReport($reader, ['target' => ['rustdesk_id' => 'hidden']])->viewData('count'))->toBe(0);
});

it('keeps ownership and group membership private for readers of a shared device group', function () {
    $reader = User::factory()->create();
    $reader->deviceGroups()->attach($this->customer);
    Device::withoutEvents(fn () => Device::where('rustdesk_id', 'source1')->update(['device_group_id' => $this->customer->id]));
    $r = connectionReport($reader);
    $r->assertDontSee('source-user_id')->assertDontSee('target-user_group_id');

    expect($r->viewData('count'))->toBe(4)
        ->and($r->viewData('unique'))->toBe(12600)
        ->and(array_column($r->viewData('operators'), 'name'))->toEqualCanonicalizing(['source1', 'source2']);
    $r->set('source', ['user_id' => (string) $this->operator->id])->assertHasErrors('source');
    $r->set('target', ['user_group_id' => (string) $this->team->id])->assertHasErrors('target');
});

it('checks the audit permission again on export', function (string $action) {
    $role = Role::create(['name' => 'Auditor', 'permissions' => Role::normalizePermissions(['audit' => 'r'])]);
    $this->operator->update(['role_id' => $role->id]);
    $reader = $this->operator->fresh();
    $r = connectionReport($reader);

    $role->update(['permissions' => Role::normalizePermissions([])]);
    $reader->refresh(); // what the next request would load

    $r->call($action)->assertForbidden();
})->with(['export', 'exportXlsx']);

it('lists the page under Logs', function () {
    $this->actingAs($this->admin)->get('/logs/connection-report')->assertOk()
        ->assertSee(__('report.title'))->assertSee(route('logs.connection-report'));
});
