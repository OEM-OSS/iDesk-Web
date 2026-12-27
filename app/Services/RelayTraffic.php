<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Historical traffic comes exclusively from completed session reports. */
final class RelayTraffic
{
    private const DAYS = [1, 7, 30];

    /** Node ID 0 is unattributed legacy traffic. All periods include today. */
    public function totals(): array
    {
        $day = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $key = 'relay:traffic:'.Setting::get('relay_runtime_epoch', '0').':'.$day->timestamp;
        try {
            $cached = Cache::store('relay_runtime')->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // A cache outage must not prevent reading the session history.
        }

        // Subtract calendar days before converting to UTC (including DST changes).
        $start = [];
        foreach (self::DAYS as $days) {
            $start[$days] = $day->subDays($days - 1)->utc()->toDateTimeString();
        }
        $query = DB::table('relay_sessions')->select('relay_node_id')
            ->whereNotNull('ended_at')->where('started_at', '>=', $start[30])
            ->where('started_at', '<', $day->addDay()->utc()->toDateTimeString())
            ->groupBy('relay_node_id');
        foreach ($start as $days => $since) {
            $query->selectRaw("SUM(CASE WHEN started_at >= ? THEN bytes ELSE 0 END) AS bytes_{$days}", [$since])
                ->selectRaw("SUM(CASE WHEN started_at >= ? THEN 1 ELSE 0 END) AS sessions_{$days}", [$since]);
        }
        $zero = array_fill_keys(self::DAYS, ['bytes' => 0, 'sessions' => 0]);
        $totals = ['all' => $zero, 0 => $zero];
        foreach ($query->get() as $row) {
            foreach (self::DAYS as $days) {
                foreach (['bytes', 'sessions'] as $metric) {
                    $value = (int) $row->{$metric.'_'.$days};
                    $totals[(int) $row->relay_node_id][$days][$metric] = $value;
                    $totals['all'][$days][$metric] += $value;
                }
            }
        }

        try {
            Cache::store('relay_runtime')->put($key, $totals, 300);
        } catch (Throwable) {
            // Best-effort aggregation cache only.
        }

        return $totals;
    }
}
