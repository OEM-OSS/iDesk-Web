<?php

namespace App\Http\Controllers;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\DeviceShareSession;
use App\Models\Setting;
use App\Services\ServerLink;
use App\Support\IceServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The page a share link opens, for people without a console account
 * (docs/share-links.md).
 *
 * Links look like /s#<token>. The fragment never reaches the server, so the
 * token is in no access log: the page posts it to start(). The viewer then
 * connects with the ordinary web client and no password, so the device
 * opens the client's accept window and the person there decides. The console
 * only checks the link, its expiry and its viewer limit, and keeps the log.
 */
class ShareController extends Controller
{
    public function show(): Response
    {
        abort_unless(config('idesk.share_links'), 404);

        $messages = array_replace(
            (array) trans('webclient', [], 'en'),
            (array) trans('webclient'),
        );

        return response()
            ->view('share', ['messages' => $messages])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store')
            ->header('X-Frame-Options', 'DENY');
    }

    /** Claim a viewer slot and hand out what the web client needs to connect. */
    public function start(Request $request): JsonResponse
    {
        abort_unless(config('idesk.share_links'), 404);
        $share = DeviceShare::findUsableByToken($this->linkInput($request, 'token'));
        if (! $share) {
            return $this->refuse(404, 'link_invalid');
        }

        $key = Str::random(48);
        $session = new DeviceShareSession([
            'key_hash' => hash('sha256', $key),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'started_at' => now(),
            'last_seen_at' => now(),
        ]);
        $result = $this->claimSlot($share, $session, $ticket);
        if ($result !== 'ok') {
            return $result === 'full'
                ? $this->refuse(409, 'link_full')
                : $this->refuse(404, 'link_invalid');
        }

        /** @var Device $device */
        $device = $share->device;
        ConsoleAudit::system('device.share.open', 'Share link "'.$share->label.'" opened for device '.$device->rustdesk_id.' from '.$request->ip(), 'device', $device->rustdesk_id);

        [$wsIdUrl] = WebClientPageController::wsUrls($request);
        $relay = WebClientPageController::relayRoute($request);

        return response()->json([
            'session' => $key,
            'label' => $share->label,
            'device_name' => (string) ($device->alias ?: $device->hostname ?: $device->rustdesk_id),
            'expires_at' => $share->expires_at->getTimestamp(),
            'ping_seconds' => DeviceShareSession::PING_SECONDS,
            'client' => [
                'peerId' => $device->rustdesk_id,
                'serverKeyB64' => Setting::server('public_key'),
                'wsIdUrl' => $wsIdUrl,
                'wsRelayUrl' => $relay['ws_relay_url'],
                'relayNodeUid' => $relay['relay_node_uid'],
                'relayServer' => $relay['relay_server'],
                'relayPoolVersion' => $relay['relay_pool_version'],
                'relayCandidates' => $relay['relay_candidates'],
                'relayCandidateVersion' => $relay['relay_candidate_version'],
                'myId' => 'share-'.$share->id,
                // Shown in the device's accept window.
                'myName' => Str::limit($share->label, 60, '').' (share link)',
                'signalToken' => $ticket,
                'webrtc' => IceServers::forShareViewer(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * The share page is still open. Answers with a fresh hbbs ticket, which
     * lives at most a minute (ServerLink::shareTicket). 410 tells the page to
     * disconnect.
     */
    public function ping(Request $request): JsonResponse
    {
        abort_unless(config('idesk.share_links'), 404);
        $session = $this->session($request);
        if (! $session?->share) {
            return $this->refuse(410, 'link_ended');
        }
        $result = $this->claimSlot($session->share, $session, $ticket);
        if ($result !== 'ok') {
            return $this->refuse(410, $result === 'full' ? 'link_full' : 'link_ended');
        }

        return response()
            ->json(['ok' => true, 'signal_token' => $ticket] + WebClientPageController::relayRoute($request))
            ->header('Cache-Control', 'no-store');
    }

    /** The share page was closed. */
    public function end(Request $request): JsonResponse
    {
        abort_unless(config('idesk.share_links'), 404);
        $this->session($request)?->forceFill(['ended_at' => now()])->save();

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    /**
     * Lock even a live slot and sign from the locked device and expiry.
     *
     * @return 'ok'|'ended'|'full'
     */
    private function claimSlot(DeviceShare $share, DeviceShareSession $session, ?string &$ticket = null): string
    {
        $ticket = null;

        return DB::transaction(function () use ($share, $session, &$ticket) {
            // SQLite ignores FOR UPDATE. Reserve its writer before the first
            // read, even if a same-second ping leaves last_seen_at unchanged.
            if (DB::getDriverName() === 'sqlite') {
                DB::table('device_shares')->where('id', $share->id)->update(['id' => DB::raw('id')]);
            }
            // Match issuance and offboarding order. Do not save a stale viewer
            // over a concurrent /end or a replaced session.
            $creator = $share->user()->lockForUpdate()->first();
            $device = $share->device()->lockForUpdate()->first();
            $locked = DeviceShare::whereKey($share->id)->lockForUpdate()->first();
            if (! $locked || ! hash_equals($locked->token_hash, $share->token_hash)) {
                return 'ended';
            }
            $viewer = $session->exists
                ? $locked->sessions()->whereKey($session->id)->where('key_hash', $session->key_hash)
                    ->whereNull('ended_at')->lockForUpdate()->first()
                : clone $session;
            if (! $viewer) {
                return 'ended';
            }
            $locked->setRelation('user', $creator)->setRelation('device', $device);
            if (! $creator || ! $device || (int) $locked->device_id !== $device->id
                || (int) $locked->user_id !== $creator->id || ! $locked->expires_at?->isFuture()
                || ! $locked->isUsable()) {
                if ($viewer->exists) {
                    $viewer->forceFill(['ended_at' => now()])->save();
                }

                return 'ended';
            }

            $new = ! $viewer->exists;
            $needsSlot = $new || $viewer->last_seen_at->lte(now()->subSeconds(DeviceShareSession::LIVE_SECONDS));
            // Include the candidate in the live count under the same lock.
            $viewer->last_seen_at = now();
            $locked->sessions()->save($viewer);
            if ($needsSlot && $locked->sessions()->live()->count() > $locked->max_viewers) {
                if ($new) {
                    $viewer->delete();
                } else {
                    $viewer->forceFill(['ended_at' => now()])->save();
                }

                return 'full';
            }
            if ($new) {
                $locked->forceFill(['last_used_at' => now()])->save();
                $share->setRawAttributes($locked->getAttributes(), true)
                    ->setRelation('device', $device)->setRelation('user', $creator);
            }
            $ticket = ServerLink::shareTicket($locked);

            return 'ok';
        }, 3);
    }

    private function linkInput(Request $request, string $field): string
    {
        $value = $request->input($field);
        if (! is_string($value)) {
            abort($this->refuse(404, 'link_invalid'));
        }

        return $value;
    }

    /** The open session for this token and session key, or null. */
    private function session(Request $request): ?DeviceShareSession
    {
        $token = $this->linkInput($request, 'token');
        $key = $this->linkInput($request, 'session');
        if (! DeviceShare::validTokenFormat($token) || $key === '') {
            return null;
        }

        return DeviceShareSession::query()
            ->with('share.device', 'share.user')
            ->where('key_hash', hash('sha256', $key))
            ->whereNull('ended_at')
            ->whereHas('share', fn ($q) => $q->where('token_hash', DeviceShare::hashToken($token)))
            ->first();
    }

    private function refuse(int $status, string $reason): JsonResponse
    {
        return response()
            ->json(['reason' => $reason, 'error' => match ($reason) {
                'link_full' => __('shares.link_full'),
                'link_ended' => __('shares.link_ended'),
                default => __('shares.link_invalid'),
            }], $status)
            ->header('Cache-Control', 'no-store');
    }
}
