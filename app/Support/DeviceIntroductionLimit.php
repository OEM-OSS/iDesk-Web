<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/** Additional protection for unknown devices behind the fleet-wide sync limit. */
final class DeviceIntroductionLimit
{
    public const MAX_UNKNOWN = 60;

    public const MAX_PENDING = 20;

    private const WINDOW = 60;

    public static function allows(?string $ip, string $id, bool $reservePending = false): bool
    {
        $key = 'device-introductions:'.hash('sha256', (string) $ip);
        $device = hash('sha256', $id);

        try {
            // Reserve before inserting. A retry, concurrent introduction or
            // heartbeat followed by sysinfo only spends one slot per ID.
            return Cache::lock('check:'.$key, 5)->block(1, function () use ($key, $device, $reservePending): bool {
                $now = now()->timestamp;
                $window = Cache::get($key);
                if (! $window || $window['expires'] <= $now) {
                    $window = ['expires' => $now + self::WINDOW, 'ids' => [], 'pending' => []];
                }

                // Refuse only the new reservation. An earlier heartbeat can
                // still be followed by sysinfo after another ID hits a limit.
                if (! isset($window['ids'][$device]) && count($window['ids']) >= self::MAX_UNKNOWN) {
                    return false;
                }
                if ($reservePending && ! isset($window['pending'][$device]) && count($window['pending']) >= self::MAX_PENDING) {
                    return false;
                }

                $window['ids'][$device] = true;
                if ($reservePending) {
                    $window['pending'][$device] = true;
                }

                return Cache::put($key, $window, $window['expires'] - $now);
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }
}
