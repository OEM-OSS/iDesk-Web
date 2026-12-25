<?php

namespace App\Services;

use App\Models\AuditConnection;
use App\Models\RelaySession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How a connection got through: relayed, direct, or on the LAN (issue #130).
 *
 * Two sources, neither enough alone:
 *
 * - hbbs tags the request it sends a device (`cd1/lan`, `cd1/punch`,
 *   `cd1/punch-webrtc`, `cd1/relay`) and RustDesk 1.5+ devices echo the tag
 *   in their connection audit. That says how the attempt started, not where
 *   it ended: one punch hole starts TCP, UDP, IPv6, WebRTC and sometimes
 *   relay attempts at once, all carrying the same tag.
 * - hbbr reports every session it carries (RelaySession). That is the only
 *   proof a session was relayed, and it works for any client version.
 *
 * Every attempt the device opens posts its own audit row, and the losing
 * attempts close within seconds without logging in. A relay session is
 * therefore linked to one row only, the one it carried: the row that logged
 * in if there is one, and only while the relay lived as long as that row.
 */
class ConnectionPath
{
    public const PATHS = ['lan', 'punch', 'punch-webrtc', 'relay'];

    private const TAG_PREFIX = 'cd1/';

    /** A relay session and the device's record of it start this close together. */
    public const MATCH_WINDOW_SECONDS = 30;

    /** A carried session's relay closes within this of the device's close. */
    public const END_SLACK_SECONDS = 15;

    /** More than a losing attempt ever carries before it is dropped. */
    public const CARRIED_BYTES = 1_048_576;

    /** hbbr's ConnType => the console's session type (AuditConnection::TYPE_LABELS). */
    private const RELAY_TYPES = [0 => 0, 1 => 1, 2 => 2, 3 => 2, 4 => 3, 5 => 4];

    /** The path out of the device's conn_audit_ref, or null when it is not ours. */
    public static function fromTag(mixed $tag): ?string
    {
        if (! is_string($tag) || ! str_starts_with($tag, self::TAG_PREFIX)) {
            return null;
        }
        $path = substr($tag, strlen(self::TAG_PREFIX));

        return in_array($path, self::PATHS, true) ? $path : null;
    }

    public static function sessionType(int $relayConnType): int
    {
        return self::RELAY_TYPES[$relayConnType] ?? 0;
    }

    public static function linkRelay(RelaySession $relay): void
    {
        self::reconcile($relay->rustdesk_id, $relay->started_at ?? $relay->created_at);
    }

    public static function refresh(AuditConnection $row): void
    {
        self::reconcile($row->rustdesk_id, $row->created_at ?? now());
    }

    /**
     * Two controllers can start a second apart. Reconsider overlapping reports
     * together so retries and reversed delivery cannot overwrite another link.
     * There is no shared connection UUID in the device audit.
     */
    private static function reconcile(string $device, Carbon $at): void
    {
        DB::transaction(function () use ($device, $at) {
            $radius = self::MATCH_WINDOW_SECONDS * 2;
            $relays = RelaySession::query()
                ->where('rustdesk_id', $device)
                ->whereBetween('started_at', [$at->copy()->subSeconds($radius), $at->copy()->addSeconds($radius)])
                ->orderBy('started_at')->orderBy('uuid')
                ->lockForUpdate()->get()->keyBy('id');
            if ($relays->isEmpty()) {
                return;
            }

            // Include obsolete links for cleanup, but never claim a row
            // already assigned to a session outside this reconciliation.
            $start = $relays->first()->started_at->copy()->subSeconds(self::MATCH_WINDOW_SECONDS);
            $end = $relays->last()->started_at->copy()->addSeconds(self::MATCH_WINDOW_SECONDS);
            $rows = AuditConnection::query()
                ->where('rustdesk_id', $device)
                ->where(fn ($q) => $q->whereBetween('created_at', [$start, $end])
                    ->orWhereIn('relay_session_id', $relays->keys()))
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn ($row) => $row->relay_session_id === null || $relays->has($row->relay_session_id));

            $candidates = [];
            foreach ($relays as $relay) {
                $scores = [];
                $closedAttempts = [];
                foreach ($rows as $row) {
                    if (! $row->created_at) {
                        continue;
                    }
                    $distance = abs($row->created_at->diffInSeconds($relay->started_at));
                    if ($distance > self::MATCH_WINDOW_SECONDS
                        || ($row->from_peer && (int) $row->conn_type !== $relay->conn_type)
                        || ! self::carried($relay, $row)) {
                        continue;
                    }
                    // IP is a hint only. Several controllers may share a NAT.
                    $sameIp = $relay->controller_ip && $relay->controller_ip === $row->ip;
                    $scores[$row->id] = [$row->from_peer ? 0 : 1, $sameIp ? 0 : 1, $distance, $row->id];

                    // A small relay that closed alongside an unauthenticated
                    // punch attempt can lose even a very short race. Keep the
                    // normal clock tolerance when there is no competing row.
                    if (! $row->from_peer && $sameIp && $distance <= 3
                        && in_array($row->path, ['punch', 'punch-webrtc'], true)
                        && $relay->bytes < self::CARRIED_BYTES
                        && $relay->ended_at && $row->closed_at
                        && abs($relay->started_at->diffInSeconds($relay->ended_at)) <= self::END_SLACK_SECONDS
                        && abs($relay->ended_at->diffInSeconds($row->closed_at)) <= 1) {
                        $closedAttempts[$row->path][$row->id] = true;
                    }
                }
                if ($closedAttempts !== []) {
                    $lost = [];
                    $simultaneous = [];
                    foreach ($rows as $row) {
                        if (! isset($scores[$row->id]) || ! $row->from_peer
                            || $row->ip !== $relay->controller_ip || $scores[$row->id][2] > 3
                            || ! $row->closed_at) {
                            continue;
                        }
                        if (abs($row->closed_at->diffInSeconds($relay->ended_at)) <= 1) {
                            $simultaneous[$row->id] = true;
                        } elseif ($row->closed_at->gt($relay->ended_at) && isset($closedAttempts[$row->path])) {
                            $lost += $closedAttempts[$row->path];
                        }
                    }
                    // Do not reassign a known lost race to an unrelated login
                    // just because it also ended inside the clock tolerance.
                    if ($lost !== []) {
                        $scores = array_intersect_key($scores, $lost + $simultaneous);
                    }
                }
                asort($scores);
                $candidates[$relay->id] = $scores;
            }
            $assigned = [];
            // Match logins first, then account for unauthenticated attempts.
            foreach ([0, 1] as $tier) {
                foreach ($candidates as $relayId => $scores) {
                    if (! in_array($relayId, $assigned, true)) {
                        self::assign($relayId, $tier, $candidates, $assigned);
                    }
                }
            }
            foreach ($rows as $row) {
                $id = $assigned[$row->id] ?? null;
                if ($row->relay_session_id !== $id) {
                    $row->forceFill(['relay_session_id' => $id])->saveQuietly();
                }
            }
        }, 3);
    }

    /**
     * Prefer a free row. If the sole candidate is occupied, follow the
     * earlier report to its alternatives and move it only if the entire
     * chain can still be matched.
     */
    private static function assign(int $start, int $tier, array $candidates, array &$assigned): void
    {
        $queue = [$start];
        $via = [$start => null];
        for ($i = 0; isset($queue[$i]); $i++) {
            $relayId = $queue[$i];
            foreach ($candidates[$relayId] as $rowId => $score) {
                if ($score[0] > $tier) {
                    break;
                }
                $owner = $assigned[$rowId] ?? null;
                if ($owner === null) {
                    while (true) {
                        $assigned[$rowId] = $relayId;
                        if ($relayId === $start) {
                            return;
                        }
                        [$relayId, $rowId] = $via[$relayId];
                    }
                }
                if (! array_key_exists($owner, $via)) {
                    $via[$owner] = [$relayId, $rowId];
                    $queue[] = $owner;
                }
            }
        }
    }

    /**
     * Did this relay session carry this connection, rather than lose the
     * race to another attempt?
     */
    private static function carried(RelaySession $relay, AuditConnection $row): bool
    {
        if ($relay->bytes >= self::CARRIED_BYTES) {
            return true;
        }
        // Still relaying: the connection's own close may simply not be in yet.
        if ($relay->ended_at === null) {
            return true;
        }
        // The relay closed and the connection goes on: another attempt won.
        if ($row->closed_at === null) {
            return false;
        }

        return $relay->ended_at->gte($row->closed_at->copy()->subSeconds(self::END_SLACK_SECONDS));
    }

    /** Unix seconds from a report, clamped to now: a skewed clock must not date the future. */
    public static function reportedTime(mixed $seconds): ?Carbon
    {
        if (! is_numeric($seconds) || (int) $seconds <= 0) {
            return null;
        }
        $at = Carbon::createFromTimestamp((int) $seconds);

        return $at->gt(now()) ? now() : $at;
    }
}
