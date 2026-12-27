<?php

namespace App\Services;

use App\Models\ConsoleAudit;
use App\Models\NotificationDelivery;
use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Evaluate edges off the request path. One state per node, never a row per sample. */
class RelayAlerts
{
    public const EVENTS = [
        'relay.offline' => 'Relay TCP unreachable',
        'relay.online' => 'Relay TCP recovered',
        'relay.heartbeat_timeout' => 'Relay heartbeat timed out',
        'relay.heartbeat_recovered' => 'Relay heartbeat recovered',
        'relay.high_load' => 'High relay load',
        'relay.load_recovered' => 'Relay load recovered',
        'relay.wss_down' => 'Web relay unavailable',
        'relay.wss_recovered' => 'Web relay recovered',
        'relay.probe_degraded' => 'Relay probes degraded',
        'relay.probe_recovered' => 'Relay probes recovered',
        'relay.drain_completed' => 'Relay drained',
    ];

    private const PAIRS = [
        'tcp' => ['relay.offline', 'relay.online'],
        'heartbeat' => ['relay.heartbeat_timeout', 'relay.heartbeat_recovered'],
        'capacity' => ['relay.high_load', 'relay.load_recovered'],
        'wss' => ['relay.wss_down', 'relay.wss_recovered'],
        'probe' => ['relay.probe_degraded', 'relay.probe_recovered'],
        'drain' => ['relay.drain_completed'],
    ];

    private AppriseNotifications $notifications;

    public function __construct(AppriseNotifications $notifications)
    {
        $this->notifications = $notifications->forScheduler();
    }

    public static function related(string $event): array
    {
        foreach (self::PAIRS as $pair) {
            if (in_array($event, $pair, true)) {
                return $pair;
            }
        }

        return [$event];
    }

    // A 12-second joint failure can be entirely between scheduled sweeps.
    public function noteDegraded(int $version): void
    {
        $epoch = Setting::get('relay_runtime_epoch', '0');
        Cache::store('relay_runtime')->put("relay:degraded:$epoch:$version", true, 120);
    }

    private function subject(?RelayNode $node, array $summary, bool $forDelivery = true): string
    {
        $uid = $node ? strtolower($node->node_uid) : 'pool';
        $identity = [$summary['epoch'], $node?->credential?->generation, $node?->credential?->instance_uid];
        if ($forDelivery) {
            $identity[] = $node?->credential?->boot_id;
            $identity[] = $node?->config_version ?? $summary['version'];
        }

        return 'relay:'.$uid.':'.hash('sha256', implode('|', $identity));
    }

    private function aggregate(array $summary, bool $last, bool $recent): bool
    {
        // Once grace ends, a pool still entirely down remains a single incident.
        return $summary['probe_degraded'] || (($recent || $last) && $summary['published'] > 0 && ! $summary['active']);
    }

    /** Return true when per-node TCP notifications must be coalesced. */
    public function observePool(array $summary): bool
    {
        if ($summary['applied_version'] === null) {
            return false;
        }

        $cache = Cache::store('relay_runtime');
        $key = 'relay:edges:'.$this->subject(null, $summary);
        $last = $cache->get($key);
        $recent = (bool) $cache->pull('relay:degraded:'.$summary['epoch'].':'.$summary['version']);
        $current = $this->aggregate($summary, $last === true, $recent);
        if (! $cache->put($key, $current, 86400)) {
            return $current;
        }
        if ($recent && ! $current && ! $last) {
            // Keep the incident in the audit trail without paging for a past outage.
            $this->emit(null, $summary, 'probe', 'relay.probe_degraded', false);
            $this->emit(null, $summary, 'probe', 'relay.probe_recovered', false);
        } elseif ($current !== $last && ($current || $last !== null)) {
            $this->emit(null, $summary, 'probe', self::PAIRS['probe'][$current ? 0 : 1]);
        }

        return $current;
    }

    public function eligible(RelayNode $node): bool
    {
        return $node->enabled && ($node->kind !== 'embedded' || config('idesk.embedded_hbbr'))
            && ($node->kind === 'legacy' || ($node->credential?->instance_uid && ! $node->credential->revoked_at));
    }

    private function observations(RelayNode $node, array $state, bool $joint): array
    {
        if ($node->draining) {
            return ['drain' => $state['drain'] === 'drained' ? 'relay.drain_completed' : null];
        }

        return [
            'tcp' => $joint ? null : match ($state['tcp']) {
                '0' => 'relay.offline', '1' => 'relay.online', default => null,
            },
            'heartbeat' => match ($state['heartbeat']) {
                'timeout' => 'relay.heartbeat_timeout', 'fresh' => 'relay.heartbeat_recovered', default => null,
            },
            'capacity' => match ($state['load_band']) {
                'high', 'saturated' => 'relay.high_load', 'normal' => 'relay.load_recovered', default => null,
            },
            'wss' => match ($state['wss']) {
                'down' => 'relay.wss_down', 'ok' => 'relay.wss_recovered', default => null,
            },
        ];
    }

    public function observe(RelayNode $node, array $summary, array $state, bool $joint): void
    {
        if (! $this->eligible($node)) {
            return;
        }
        $cache = Cache::store('relay_runtime');
        $key = 'relay:edges:'.$this->subject($node, $summary, false);
        if ($node->draining) {
            $key .= ':drain:'.$node->config_version;
        }
        $last = $cache->get($key, []);
        $changes = [];
        foreach ($this->observations($node, $state, $joint) as $dimension => $event) {
            if (! $event || ($last[$dimension] ?? null) === $event) {
                continue;
            }
            // A healthy first sample is a baseline, not a recovery.
            if (isset($last[$dimension]) || self::PAIRS[$dimension][0] === $event) {
                $changes[$dimension] = $event;
            }
            $last[$dimension] = $event;
        }
        if (! $cache->put($key, $last, 86400)) {
            return;
        }
        foreach ($changes as $dimension => $event) {
            $this->emit($node, $summary, $dimension, $event, true, $state['load_pct'] ?? null);
        }
    }

    private function emit(?RelayNode $node, array $summary, string $dimension, string $event,
        bool $notify = true, ?float $load = null): void
    {
        $title = AppriseNotifications::eventLabel($event);
        $label = $node ? AppriseNotifications::redact($node->name).' ('.$node->node_uid.')' : 'hbbs';
        $body = $label.' · '.$title;
        if ($dimension === 'capacity' && $load !== null) {
            $body .= ' · '.round($load, 1).'%';
        }
        ConsoleAudit::system($event, $body, $node ? 'relay_node' : 'relay_pool', $node ? (string) $node->id : null);
        if ($notify) {
            $this->notifications->send($event, $title, $body, $this->subject($node, $summary),
                cooldownSubject: 'relay:'.($node ? strtolower($node->node_uid) : 'pool').':'.$dimension);
        }
    }

    /** Check the live dimension even when the recovery message was disabled or cooled down. */
    public function current(NotificationDelivery $delivery): bool
    {
        $pool = app(RelayPool::class);
        if (! $pool->managed() || $pool->pendingRestore()) {
            return false;
        }
        $summary = $pool->summary();
        try {
            $cache = Cache::store('relay_runtime');
            $last = $cache->get('relay:edges:'.$this->subject(null, $summary));
            $recent = (bool) $cache->get('relay:degraded:'.$summary['epoch'].':'.$summary['version']);
        } catch (Throwable) {
            // Do not retry unverified incidents or block unrelated notification retries.
            return false;
        }
        $joint = $this->aggregate($summary, $last === true, $recent);
        if (in_array($delivery->event, self::PAIRS['probe'], true)) {
            return $delivery->subject === $this->subject(null, $summary)
                && $summary['applied_version'] !== null && $delivery->event === self::PAIRS['probe'][$joint ? 0 : 1];
        }

        $uid = explode(':', (string) $delivery->subject)[1] ?? '';
        $node = RelayNode::with('credential')->whereRaw('LOWER(node_uid) = ?', [$uid])->first();
        if (! $node || ! $this->eligible($node) || $delivery->subject !== $this->subject($node, $summary)) {
            return false;
        }
        $state = app(RelayHealth::class)->status($node, $summary);

        return in_array($delivery->event, $this->observations($node, $state, $joint), true);
    }
}
