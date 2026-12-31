<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PruneLogs extends Command
{
    protected $aliases = ['cortendesk:prune-logs'];

    protected $signature = 'idesk:prune-logs {--days= : Override every log retention window}';

    protected $description = 'Prune session, security and administrative logs according to their retention windows';

    public const TIERS = [
        'sessions' => ['audit_connections', 'relay_sessions', 'audit_file_transfers', 'notification_deliveries'],
        'security' => ['login_logs', 'alarm_logs'],
        'audit' => ['console_audits'],
    ];

    public const TABLES = [...self::TIERS['sessions'], ...self::TIERS['security'], ...self::TIERS['audit']];

    private const CHUNK = 1000;

    public function handle(): int
    {
        $override = $this->option('days');
        $windows = $override === null
            ? self::windows(self::settings())
            : array_fill_keys(array_keys(self::TIERS), max(0, (int) $override));

        if (! array_filter($windows)) {
            $this->info('Log retention is disabled (0 days) — nothing to prune.');

            return self::SUCCESS;
        }

        $counts = self::prune($windows, now());
        foreach ($counts as $tier => $deleted) {
            $this->info("{$tier}: deleted {$deleted} log rows (retention {$windows[$tier]} days).");
        }

        return self::SUCCESS;
    }

    /** Null means inherit. Zero is a deliberate opt-out, including when the default is positive. */
    public static function settings(): array
    {
        $keys = ['log_retention_days'];
        foreach (self::TIERS as $tier => $_) {
            $keys[] = "log_retention_{$tier}_days";
        }
        $saved = Setting::query()->whereIn('key', $keys)->pluck('value', 'key');
        $settings = ['days' => (int) ($saved['log_retention_days'] ?? config('idesk.log_retention_days'))];
        foreach (self::TIERS as $tier => $_) {
            $value = trim((string) ($saved["log_retention_{$tier}_days"] ?? ''));
            $settings[$tier] = $value === '' ? null : (int) $value;
        }

        return $settings;
    }

    /** @return array<string,int> */
    public static function windows(array $settings): array
    {
        $windows = [];
        foreach (self::TIERS as $tier => $_) {
            $windows[$tier] = max(0, $settings[$tier] ?? $settings['days']);
        }

        return $windows;
    }

    /** Capture counts and upper ID bounds, never row contents, in the locked preview. */
    public static function preview(array $windows, CarbonInterface $asOf): array
    {
        $tiers = [];
        foreach (self::TIERS as $tier => $tables) {
            $days = $windows[$tier];
            $cutoff = $days > 0 ? $asOf->copy()->subDays($days) : null;
            $count = 0;
            $limits = [];
            if ($cutoff !== null) {
                foreach ($tables as $table) {
                    $stats = self::eligible($table, $cutoff)
                        ->selectRaw('COUNT(*) AS total, MAX(id) AS last_id')->first();
                    $count += (int) $stats->total;
                    $limits[$table] = (int) $stats->last_id;
                }
            }
            $tiers[$tier] = [
                'days' => $days,
                'cutoff' => $cutoff?->toIso8601String(),
                'count' => $count,
                'limits' => $limits,
            ];
        }

        return $tiers;
    }

    /** @return array<string,int> Actual deleted rows by tier, including zero for disabled tiers. */
    public static function prune(array $windows, CarbonInterface $asOf, array $preview = []): array
    {
        $counts = [];
        foreach (self::TIERS as $tier => $tables) {
            $counts[$tier] = 0;
            if ($windows[$tier] <= 0) {
                continue;
            }
            $cutoff = $asOf->copy()->subDays($windows[$tier]);
            foreach ($tables as $table) {
                $query = self::eligible($table, $cutoff);
                if ($preview !== []) {
                    $query->where('id', '<=', $preview[$tier]['limits'][$table]);
                }
                $counts[$tier] += self::deleteInBatches($query);
            }
        }

        return $counts;
    }

    /** Keep the existing fixed-cutoff entry point for callers with one window. */
    public static function pruneBefore(CarbonInterface $cutoff, int $days): string
    {
        $total = 0;
        $lines = [];
        foreach (self::TABLES as $table) {
            $deleted = self::deleteInBatches(self::eligible($table, $cutoff));
            if ($deleted > 0) {
                $lines[] = "{$table}: deleted {$deleted}";
                $total += $deleted;
            }
        }
        $lines[] = "Pruned {$total} log rows older than {$days} days.";

        return implode("\n", $lines);
    }

    public static function clearAll(): string
    {
        // Bound the clear before deleting anything, so concurrent writes survive.
        $lastIds = [];
        foreach (self::TABLES as $table) {
            $lastIds[$table] = DB::table($table)->max('id') ?? 0;
        }

        $total = 0;
        $lines = [];
        foreach ($lastIds as $table => $lastId) {
            $deleted = self::deleteInBatches(self::eligible($table)->where('id', '<=', $lastId));
            $total += $deleted;
            $lines[] = __('settings.cleared_table', ['table' => $table, 'count' => $deleted]);
        }
        $lines[] = __('settings.cleared_total', ['count' => $total]);

        return implode("\n", $lines);
    }

    private static function eligible(string $table, ?CarbonInterface $cutoff = null): Builder
    {
        return DB::table($table)
            ->when($table === 'audit_connections', fn ($q) => $q->whereNotNull('closed_at'))
            ->when($table === 'notification_deliveries', fn ($q) => $q->whereNull('next_retry_at'))
            ->when($table === 'relay_sessions', fn ($q) => $q->whereNotNull('ended_at'))
            ->when($cutoff !== null, fn ($q) => $q->where('created_at', '<', $cutoff));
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
