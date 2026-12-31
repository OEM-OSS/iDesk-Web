<?php

namespace App\Services;

use App\Support\Label;
use App\Models\ClientToken;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The console side of the link with iDesk Server (hbbs 1.1.0+), issues
 * #81, #82 and #76. hbbs pulls policy() every few seconds and enforces it;
 * it posts LAN addresses back. Wire contract: docs/server-link.md.
 */
class ServerLink
{
    public const MODE_OPEN = 'open';

    public const MODE_APPROVED = 'approved';

    public const REGISTER_MODES = ['open', 'approved', 'strict'];

    /** The authenticated page refreshes before opening another connection. */
    public const TICKET_TTL_SECONDS = 300;

    /**
     * Share link tickets live this long, or until the link expires if that
     * is sooner. The share page gets a fresh one with every ping, so ending a
     * link stops new sessions within this time even from a page that ignores
     * the end signal.
     */
    public const SHARE_TICKET_TTL_SECONDS = 60;

    /** Minimum freshness window, also used by older hbbs builds. */
    public const STALE_SECONDS = 60;

    private const PULL_CACHE_KEY = 'idesk:server-link:last-pull';

    public static function secret(): string
    {
        return (string) config('idesk.server_secret');
    }

    public static function configured(): bool
    {
        return self::secret() !== '';
    }

    /**
     * Approved-only mode: match signed-out initiators to a device by the IP
     * they registered from. Off by default. A shared public IP or a proxy
     * that rewrites source addresses makes every client behind it look alike,
     * so with it off only signed-in clients and the web client start sessions.
     */
    public static function ipMatch(): bool
    {
        return Setting::get('server_ip_match', '0') === '1';
    }

    public static function mode(): string
    {
        return Setting::get('server_access_mode', self::MODE_OPEN) === self::MODE_APPROVED
            ? self::MODE_APPROVED
            : self::MODE_OPEN;
    }

    public static function registerAuthMode(): string
    {
        $mode = Setting::get('register_auth_mode');

        return in_array($mode, self::REGISTER_MODES, true) ? $mode : self::MODE_OPEN;
    }

    /** Include recycled IDs and briefly retain a floor when an ID is purged. */
    private static function minimumRevisions(): object
    {
        $revisions = Device::withTrashed()->where('credential_rev', '>', 1)->where('rustdesk_id', '!=', '')
            ->pluck('credential_rev', 'rustdesk_id')->all();
        $retired = DB::table('device_ticket_revocations')
            ->where('expires_at', '>=', now())->where('credential_rev', '>', 1)->where('rustdesk_id', '!=', '')
            ->pluck('credential_rev', 'rustdesk_id');
        foreach ($retired as $id => $revision) {
            $revisions[$id] = max($revisions[$id] ?? 1, (int) $revision);
        }
        ksort($revisions, SORT_STRING);

        return (object) $revisions;
    }

    /**
     * What hbbs enforces. Approved means active and not in the recycle bin;
     * pending, recycled and unknown devices are simply absent. Access tokens
     * go out as sha256 hashes, keyed to the device they were issued to, so
     * hbbs can tell which device a signed-in client is.
     *
     * @return array{mode: string, register_auth_mode: string, device_min_rev: object, allow: list<string>, incoming_only: list<string>, tokens: object, ip_match: bool}
     */
    public function policy(): array
    {
        $allow = [];
        $incomingOnly = [];

        Device::query()->approved()
            ->select(['id', 'rustdesk_id', 'can_initiate'])
            ->orderBy('id')
            ->chunk(2000, function ($devices) use (&$allow, &$incomingOnly) {
                foreach ($devices as $device) {
                    if ($device->can_initiate) {
                        $allow[] = $device->rustdesk_id;
                    } else {
                        $incomingOnly[] = $device->rustdesk_id;
                    }
                }
            });

        $tokens = [];
        ClientToken::query()
            ->whereNotNull('token_hash')
            ->whereNotNull('device_id')->where('device_id', '!=', '')
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->with('device:rustdesk_id,uuid,deleted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')
            ->select(['id', 'token_hash', 'device_id', 'device_uuid'])
            ->chunkById(750, function ($rows) use (&$tokens) {
                foreach ($rows as $row) {
                    // Also check tokens issued before binding was enforced.
                    // Keep valid incoming-only mappings so hbbs can deny them.
                    if (! $row->matchesDevice($row->device)) {
                        continue;
                    }
                    $tokens[$row->token_hash] = (string) $row->device_id;
                }
            });
        ksort($tokens);
        $pool = app(RelayPool::class);

        return [
            'mode' => self::mode(),
            'register_auth_mode' => self::registerAuthMode(),
            'device_min_rev' => self::minimumRevisions(),
            'allow' => $allow,
            'incoming_only' => $incomingOnly,
            'tokens' => (object) $tokens,
            'ip_match' => self::ipMatch(),
            ...($pool->managed() && ! $pool->pendingRestore() ? ['relay_pool' => $pool->published()] : []),
        ];
    }

    /**
     * A ticket for the console's own web client, sent as the punch hole
     * token. hbbs checks the HMAC with the shared secret and lets the session
     * start; the target is still checked. Empty when the link is off.
     */
    public static function webTicket(User $user): string
    {
        if (! self::configured()) {
            return '';
        }

        return self::sign('cdw1.'.(time() + self::TICKET_TTL_SECONDS).'.web-'.$user->id);
    }

    /**
     * A ticket for a share link's viewer. Unlike webTicket() it names the
     * share's device (`cdw2`), and hbbs admits it for that device only: the
     * viewer has no account, so a ticket good for any device would let them
     * start sessions to every other device on the server. The ID server
     * must support bound tickets (1.5.0+) in approved-only mode.
     */
    public static function shareTicket(DeviceShare $share): string
    {
        if (! self::configured()) {
            return '';
        }
        $expiresAt = min(time() + self::SHARE_TICKET_TTL_SECONDS, $share->expires_at->getTimestamp());

        return self::sign('cdw2.'.$expiresAt.'.'.$share->device->rustdesk_id.'.share-'.$share->id);
    }

    private static function sign(string $signed): string
    {
        return $signed.'.'.hash_hmac('sha256', $signed, self::secret());
    }

    public static function recordPull(string $agent, ?string $interval = null, bool $supportsPool = false): void
    {
        // hbbs sleeps after each response. Allow time for the request and a retry.
        $seconds = filter_var($interval, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 300],
        ]);
        $pull = [
            'stale_after' => max(self::STALE_SECONDS, (int) $seconds + 30),
            'at' => now()->toIso8601String(),
            'agent' => mb_substr($agent, 0, 80),
            'supports_pool' => $supportsPool,
        ];
        try {
            Cache::store('relay_runtime')->put(self::PULL_CACHE_KEY.':'.Setting::get('relay_runtime_epoch', '0'), $pull, 86400);
        } catch (\Throwable) {
            // Diagnostic cache failure must not suppress the access policy.
        }
    }

    /**
     * Link state for Settings and diagnostics. `ok` is null when there is
     * nothing to enforce and no link, false when something needs the link and
     * it is missing or stale.
     *
     * @return array{configured: bool, last_pull_at: ?string, agent: ?string, fresh: bool, needed: bool, ok: ?bool, note: string}
     */
    public static function status(): array
    {
        try {
            $pull = Cache::store('relay_runtime')->get(self::PULL_CACHE_KEY.':'.Setting::get('relay_runtime_epoch', '0'));
        } catch (\Throwable) {
            $pull = null;
        }
        $at = is_array($pull) && is_string($pull['at'] ?? null) ? $pull['at'] : null;
        $window = $pull['stale_after'] ?? self::STALE_SECONDS;
        $fresh = $at !== null && Carbon::parse($at)->gt(now()->subSeconds($window));
        $needed = self::mode() === self::MODE_APPROVED
            || self::registerAuthMode() !== self::MODE_OPEN
            || Device::query()->approved()->where('can_initiate', false)->exists();
        $configured = self::configured();

        $noteCode = match (true) {
            ! $configured => 'not_configured',
            $at === null => 'never_fetched',
            ! $fresh => 'stale',
            default => 'fresh',
        };
        $noteWhen = $at === null ? '' : Carbon::parse($at)->diffForHumans();
        $note = match ($noteCode) {
            'not_configured' => 'Not configured. Approved-only mode and incoming-only devices are not enforced.',
            'never_fetched' => 'Configured, but the ID server has never fetched the policy.',
            'stale' => 'The ID server last fetched the policy '.$noteWhen.'.',
            default => 'The ID server fetched the policy '.$noteWhen.'.',
        };

        return [
            'configured' => $configured,
            'last_pull_at' => $at,
            'agent' => is_array($pull) ? ($pull['agent'] ?? null) : null,
            'fresh' => $configured && $fresh,
            'legacy_hbbs' => $configured && $fresh && empty($pull['supports_pool']),
            'needed' => $needed,
            'ok' => $configured && $fresh ? true : ($needed ? false : null),
            'note' => $note,
            'note_code' => $noteCode,
            'note_when' => $noteWhen,
        ];
    }

    /** The status note in the current language; the English note when the status carries no code. */
    public static function translatedNote(array $status): string
    {
        if (! isset($status['note_code'])) {
            return (string) ($status['note'] ?? '');
        }

        return Label::get('serverlink_note', $status['note_code'], (string) ($status['note'] ?? ''), ['when' => $status['note_when'] ?? '']);
    }
}
