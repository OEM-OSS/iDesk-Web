<?php

namespace App\Console\Commands;

use App\Models\ConsoleAudit;
use App\Models\Setting;
use App\Services\AppriseNotifications;
use App\Services\Backups\BackupService;
use App\Services\Backups\RemoteConflict;
use App\Services\Backups\RemoteSizeUnknown;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Write a backup, apply the retention tiers, then bring the off-site target in
 * line with the local list when one is configured. Scheduled daily; `--scheduled` makes it honour the
 * Settings -> Backups switch and run at most once a day, a bare call always
 * runs.
 */
class Backup extends Command
{
    protected $signature = 'idesk:backup
        {--scheduled : Run only when automatic backups are on and one is due}
        {--no-copy : Skip the off-site copy}';

    protected $aliases = ['cortendesk:backup'];

    protected $description = 'Back up the database, settings and server files into one archive';

    public function handle(BackupService $backups): int
    {
        $settings = BackupService::settings();
        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled) {
            if (! $settings['enabled']) {
                $this->info('Automatic backups are off.');

                return self::SUCCESS;
            }

            $last = Setting::get('backup_last_scheduled_at');
            $lastAt = $last ? Carbon::parse($last) : null;
            if (! BackupService::due($lastAt)) {
                $this->info('Not due (last '.$lastAt?->toDateTimeString().').');

                return self::SUCCESS;
            }
        }

        $summary = ['at' => now()->toIso8601String(), 'ok' => true, 'trigger' => $scheduled ? 'scheduled' : 'manual', 'message' => ''];

        try {
            $backup = $backups->create($scheduled ? 'scheduled' : 'manual');
        } catch (Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());
            Log::error('Backup failed', ['error' => $e->getMessage()]);
            $this->record(['at' => $summary['at'], 'ok' => false, 'trigger' => $summary['trigger'], 'message' => 'Backup failed: '.$e->getMessage()]);

            return self::FAILURE;
        }

        $this->line("Wrote {$backup['name']} (".BackupService::humanSize($backup['size']).', '.array_sum($backup['manifest']['tables']).' rows)');
        $summary['message'] = 'Wrote '.$backup['name'];

        if ($scheduled) {
            Setting::put('backup_last_scheduled_at', now()->toIso8601String());
        }

        // Even --no-copy records the intended removals for the next sync.
        $target = BackupService::target();
        try {
            $removed = $backups->applyRetention($settings['keep'], $target, $backup['name']);
            foreach ($removed as $name) {
                $this->line("Removed {$name} (retention)");
            }
            // Weekly and monthly tiers can keep an earlier archive instead.
            $summary['retained'] = ! in_array($backup['name'], $removed, true);
            if ($summary['retained']) {
                $summary['name'] = $backup['name'];
            } else {
                $summary['pruned_name'] = $backup['name'];
                $summary['message'] .= ', removed by retention';
            }
        } catch (Throwable $e) {
            $summary['name'] = $backup['name'];
            $this->error('Backup failed: '.$e->getMessage());
            Log::error('Backup retention failed', ['error' => $e->getMessage()]);
            $summary['ok'] = false;
            $summary['failed_stage'] = 'retention';
            $summary['message'] .= '. Backup failed: '.$e->getMessage();
            $this->record($summary);

            return self::FAILURE;
        }

        if (! $this->option('no-copy') && $target !== null) {
            try {
                $created = $summary['name'] ?? null;
                $sync = $backups->syncRemote($target, $created);
                foreach ($sync['uploaded'] as $name) {
                    $this->line("Copied {$name} to ".$target->label());
                }
                foreach ($sync['deleted'] as $name) {
                    $this->line("Removed {$name} from ".$target->label());
                }
                if ($created !== null && in_array($created, $sync['uploaded'], true)) {
                    $summary['copied_to'] = $settings['target'];
                    $summary['message'] .= ', copied to '.$target->label();
                } else {
                    $summary['synced_to'] = $settings['target'];
                    $summary['message'] .= '. Synced retained backups with '.$target->label();
                }
            } catch (Throwable $e) {
                $this->warn('Off-site copy failed: '.$e->getMessage());
                Log::warning('Backup off-site copy failed', ['target' => $target->label(), 'error' => $e->getMessage()]);
                $summary['ok'] = false;
                $summary['failed_stage'] = match (true) {
                    $e instanceof RemoteConflict => 'copy_conflict',
                    $e instanceof RemoteSizeUnknown => 'size_unknown',
                    default => 'copy',
                };
                $summary['message'] .= '. Off-site copy failed: '.$e->getMessage();
            }
        }

        $this->record($summary);

        return $summary['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Keep the outcome for Settings -> Backups, put it in the console log
     * (as "system" when the scheduler ran it) and send the notification.
     */
    private function record(array $summary): void
    {
        Setting::put('backup_last_result', json_encode($summary));

        $line = ucfirst($summary['trigger']).' backup: '.$summary['message'];
        $name = $summary['name'] ?? $summary['pruned_name'] ?? null;
        Auth::check()
            ? ConsoleAudit::record('backup.create', $line, 'backup', $name)
            : ConsoleAudit::system('backup.create', $line, 'backup', $name);

        $summary['ok']
            ? app(AppriseNotifications::class)->send('backup.completed', 'Backup completed', $line, 'backup')
            : app(AppriseNotifications::class)->send('backup.failed', 'Backup failed', $line, 'backup');
    }
}
