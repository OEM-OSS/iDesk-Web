<?php

use App\Livewire\BackupManager;
use App\Models\ConsoleAudit;
use App\Models\Setting;
use App\Models\User;
use App\Services\Backups\BackupService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/idesk-outcome-'.bin2hex(random_bytes(8));
    config(['idesk.backups_path' => $this->dir, 'idesk.server_dir' => '', 'idesk.embedded_server' => false]);
    $this->actingAs(User::factory()->admin()->create(['locale' => 'zh']));
    app()->setLocale('zh');
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'test-backups');
    Setting::put('backup_s3_access_key', 'example');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('example'));
    Http::preventStrayRequests();
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('does not infer an upload from a legacy result without retention evidence', function () {
    Setting::put('backup_last_result', json_encode([
        'ok' => true, 'name' => 'old.tar', 'copied_to' => 's3', 'trigger' => 'manual',
    ]));

    Livewire::test(BackupManager::class)
        ->assertSee(__('backups.run_success'))
        ->assertDontSee('已创建 old.tar')
        ->assertDontSee('已复制到');
});

it('reports weekly pruning even when the retained archive is uploaded', function (bool $skipCopy) {
    $this->travelTo(Carbon::parse('2026-04-07 10:00:00'));
    $service = app(BackupService::class);
    $old = $service->create('scheduled');
    $this->travel(1)->day();
    Setting::put('backup_keep_daily', '0');
    Setting::put('backup_keep_weekly', '1');
    Setting::put('backup_keep_monthly', '0');
    Http::fakeSequence()->push('<ListBucketResult/>')->push('');

    if ($skipCopy) {
        expect(Artisan::call('idesk:backup --no-copy'))->toBe(0);
        Http::assertNothingSent();
    } else {
        Livewire::test(BackupManager::class)->call('backupNow')
            ->assertSet('notice.tone', 'info')
            ->assertSet('notice.text', __('backups.archive_pruned'))
            ->assertSee('已与 S3 兼容存储 同步保留的备份。')
            ->assertSee('计划任务')
            ->assertDontSee('已复制到')
            ->assertDontSee('已创建 idesk-backup-');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/'.$old['name']));
    }

    $result = json_decode(Setting::get('backup_last_result'), true);
    expect(array_column($service->list(), 'name'))->toBe([$old['name']])
        ->and($result['ok'])->toBeTrue()
        ->and($result['retained'])->toBeFalse()
        ->and($result)->not->toHaveKey('name')
        ->and($result)->not->toHaveKey('copied_to')
        ->and($result['synced_to'] ?? null)->toBe($skipCopy ? null : 's3')
        ->and($result['message'])->toContain('removed by retention')
        ->and(ConsoleAudit::where('action', 'backup.create')->value('target_id'))->toBe($result['pruned_name']);
})->with([false, true]);

it('reports a copy only for a new upload of the current archive', function (bool $alreadyRemote) {
    Http::fake(function (Request $request) use ($alreadyRemote) {
        if ($request->method() !== 'GET') {
            return Http::response('');
        }
        $backup = app(BackupService::class)->list()[0];
        $object = $alreadyRemote ? "<Contents><Key>{$backup['name']}</Key><Size>{$backup['size']}</Size></Contents>" : '';

        return Http::response("<ListBucketResult>{$object}</ListBucketResult>");
    });

    $component = Livewire::test(BackupManager::class)->call('backupNow')
        ->assertSee('已创建 idesk-backup-')
        ->assertSee('>手动</span>', false)
        ->assertSee('· 手动</span>', false);
    $result = json_decode(Setting::get('backup_last_result'), true);
    expect($result['retained'])->toBeTrue()
        ->and($result['name'])->toBe(app(BackupService::class)->list()[0]['name']);
    if ($alreadyRemote) {
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
        expect($result)->not->toHaveKey('copied_to');
        $component->assertSee('同步保留的备份')->assertDontSee('已复制到');
    } else {
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT');
        expect($result['copied_to'])->toBe('s3');
        $component->assertSee('已复制到 S3 兼容存储');
    }
})->with([false, true]);
