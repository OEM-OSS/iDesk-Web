<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Delete audit/log rows older than the configured retention window.
 * A zero retention window disables scheduled pruning. An explicit clear from
 * the maintenance screen is independent of that policy.
 * Scheduled daily; also runnable from Settings ("Prune now") or the CLI.
 */
class PruneLogs extends Command
{
    protected $aliases = ['cortendesk:prune-logs'];

    protected $signature = 'idesk:prune-logs {--days= : Override the configured retention window}';

    protected $description = 'Prune audit logs older than the configured retention window';

    /** Tables covered by retention; each has a created_at column. */
    public const TABLES = [
        'audit_connections',
        'relay_sessions',
        'audit_file_transfers',
        'login_logs',
        'alarm_logs',
        'console_audits',
        'notification_deliveries',
    ];

    private const CHUNK = 1000;

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : (int) (Setting::get('log_retention_days', (string) config('idesk.log_retention_days')) ?: 0);

        if ($days <= 0) {
            $this->info('Log retention is disabled (0 days) — nothing to prune.');

            return self::SUCCESS;
        }

        $this->info(self::pruneBefore(now()->subDays($days), $days));

        return self::SUCCESS;
    }

    /** Use the cutoff shown at confirmation, even if the user waited before clicking. */
    public static function pruneBefore(CarbonInterface $cutoff, int $days): string
    {
        $counts = self::deleteMatching($cutoff);
        $lines = [];
        foreach ($counts as $table => $deleted) {
            if ($deleted > 0) {
                $lines[] = "{$table}: deleted {$deleted}";
            }
        }
        $total = array_sum($counts);
        $lines[] = "Pruned {$total} log rows older than {$days} days.";

        return implode("\n", $lines);
    }

    public static function clearAll(): string
    {
        $counts = self::deleteMatching(null);
        $lines = [];
        foreach ($counts as $table => $deleted) {
            $lines[] = __('settings.cleared_table', ['table' => $table, 'count' => $deleted]);
        }
        $lines[] = __('settings.cleared_total', ['count' => array_sum($counts)]);

        return implode("\n", $lines);
    }

    /** @return array<string,int> */
    private static function deleteMatching(?CarbonInterface $cutoff): array
    {
        // Bound a full clear before deleting anything, so concurrent logging
        // cannot keep extending the operation or erase a later audit event.
        $lastIds = [];
        if ($cutoff === null) {
            foreach (self::TABLES as $table) {
                $lastIds[$table] = DB::table($table)->max('id') ?? 0;
            }
        }

        $counts = [];
        foreach (self::TABLES as $table) {
            $query = DB::table($table)
                ->when($table === 'audit_connections', fn ($q) => $q->whereNotNull('closed_at'))
                ->when($table === 'notification_deliveries', fn ($q) => $q->whereNull('next_retry_at'))
                ->when($table === 'relay_sessions', fn ($q) => $q->whereNotNull('ended_at'));
            if ($cutoff === null) {
                $query->where('id', '<=', $lastIds[$table]);
            } else {
                $query->where('created_at', '<', $cutoff);
            }

            $counts[$table] = self::deleteInBatches($query);
        }

        return $counts;
    }

    /** Callers supply the full visibility, session and cutoff constraints. */
    public static function deleteInBatches(Builder $query): int
    {
        $deleted = 0;
        $after = null;
        do {
            $ids = (clone $query)->when($after !== null, fn ($q) => $q->where('id', '>', $after))
                ->reorder('id')->limit(self::CHUNK)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            // Recheck eligibility in the DELETE and avoid SQLite's parameter limit.
            $deleted += (clone $query)->reorder()->whereIntegerInRaw('id', $ids)->delete();
            $after = $ids->last();
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }
}
