<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\RelayNode;
use App\Models\RelaySession;
use App\Services\ConnectionPath;
use App\Services\RelayPool;
use App\Services\ServerLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints iDesk Server (hbbs and hbbr) calls. Authenticated by the shared
 * secret (VerifyServerSecret). Contract: docs/server-link.md.
 */
class ServerLinkController extends Controller
{
    private const MAX_POLICY_BYTES = 16 * 1024 * 1024;

    /** Most addresses one report may carry. hbbs batches every few seconds. */
    public const MAX_ADDRS = 500;

    /** Most relay session reports one request may carry. hbbr sends up to 500. */
    public const MAX_SESSIONS = 500;

    /**
     * GET /api/server/policy: the device policy hbbs enforces. ETag'd, so an
     * unchanged policy costs hbbs a 304.
     */
    public function policy(Request $request, ServerLink $link): Response
    {
        $policy = $link->policy();
        if (isset($policy['relay_pool'])) {
            $pool = app(RelayPool::class);
            $pool->acknowledge($request, $policy['relay_pool']);
            if ($request->header('X-IDesk-Relay-Runtime') === '1') {
                $policy['relay_runtime'] = $pool->runtime($policy['relay_pool']);
            }
        }
        $response = response()->json($policy);
        if (isset($policy['relay_runtime']) && strlen((string) $response->getContent()) > self::MAX_POLICY_BYTES) {
            unset($policy['relay_runtime']);
            $response = response()->json($policy);
        }
        ServerLink::recordPull((string) $request->userAgent(), $request->header('X-IDesk-Policy-Interval'),
            $request->header('X-IDesk-Relay-Capability') === '1' || $request->hasHeader('X-IDesk-Relay-Applied-Version'));
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        // hbbs renews a live overlay only for the exact ETag it sent.
        if ($request->header('If-None-Match') === $response->getEtag()) {
            $response->setNotModified();
        }

        return $response;
    }

    /**
     * POST /api/server/local-addrs: LAN addresses hbbs learned during
     * connection setup (issue #76). Unknown and recycled devices are skipped.
     */
    public function localAddrs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'addrs' => ['required', 'array', 'max:'.self::MAX_ADDRS],
            'addrs.*.id' => ['required', 'string', 'max:100'],
            'addrs.*.ip' => ['required', 'ip'],
            'addrs.*.seen_at' => ['nullable', 'integer', 'min:0'],
        ]);

        $now = now();
        $updated = 0;

        // Check existence before writing so registration racing this request
        // cannot turn a missed update into a false acknowledgement. Recycled
        // IDs and stale timestamps are terminal, not registration races.
        $rows = array_values($data['addrs']);
        $known = array_fill_keys(Device::withTrashed()
            ->whereIn('rustdesk_id', array_column($rows, 'id'))
            ->pluck('rustdesk_id')->all(), true);
        $missing = [];
        foreach ($rows as $index => $addr) {
            $seen = isset($addr['seen_at']) ? Carbon::createFromTimestamp($addr['seen_at']) : $now;
            if ($seen->gt($now)) {
                $seen = $now;
            }

            // Check the timestamp in the write itself. A slower request must
            // not overwrite a newer observation committed by another worker.
            $written = Device::query()
                ->where('rustdesk_id', $addr['id'])
                ->where(fn ($q) => $q->whereNull('lan_ip_seen_at')->orWhere('lan_ip_seen_at', '<=', $seen))
                ->update(['lan_ip' => $addr['ip'], 'lan_ip_seen_at' => $seen]);
            $updated += $written;
            if (! $written && ! isset($known[$addr['id']])) {
                $missing[] = $index;
            }
        }

        // An optional list of zero-based positions, local to this HTTP batch.
        // Old hbbs versions continue to see the original status and body.
        $response = response()->json(['updated' => $updated]);
        if ($missing !== []) {
            $response->headers->set('X-IDesk-Unregistered', implode(',', $missing));
        }

        return $response;
    }

    /**
     * POST /api/server/relay-sessions: sessions hbbr carried (issue #130),
     * once when a pair opens and again with ended_at and bytes when it
     * closes. Upserted on uuid; batches can arrive late or twice.
     */
    public function relaySessions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sessions' => ['required', 'array', 'max:'.self::MAX_SESSIONS],
            'sessions.*.uuid' => ['required', 'string', 'max:64'],
            'sessions.*.id' => ['required', 'string', 'max:100'],
            'sessions.*.conn_type' => ['nullable', 'integer', 'min:0', 'max:255'],
            'sessions.*.controller_ip' => ['nullable', 'ip'],
            'sessions.*.device_ip' => ['nullable', 'ip'],
            'sessions.*.started_at' => ['nullable', 'integer', 'min:0'],
            'sessions.*.ended_at' => ['nullable', 'integer', 'min:0'],
            'sessions.*.bytes' => ['nullable', 'integer', 'min:0'],
        ]);

        $node = $request->attributes->get('authenticated_relay');
        $boot = $request->header('X-IDesk-Boot-Id');
        $credential = $node?->credential;
        // Older hbbr versions bind their heartbeat boot without tagging sessions.
        $late = $credential?->boot_id !== null
            && ($boot === null ? $credential->reports_boot_id : $boot !== $credential->boot_id);
        DB::transaction(function () use ($data, $node, $late, $boot, $credential) {
            foreach ($data['sessions'] as $report) {
                $this->storeSession($report, $node, $late);
            }
            // Nodes already running at upgrade can prove support with an
            // accepted batch. VerifyRelayNode holds the credential lock.
            if ($boot !== null && $boot === $credential?->boot_id && ! $credential->reports_boot_id) {
                $credential->reports_boot_id = true;
                $credential->save();
            }
        }, 3);

        return response()->json(['stored' => count($data['sessions'])]);
    }

    private function storeSession(array $report, ?RelayNode $node, bool $late): void
    {
        // A concurrent insert may win. Re-read its owner under lock before updating.
        RelaySession::firstOrCreate(['uuid' => $report['uuid']], [
            'rustdesk_id' => $report['id'], 'relay_node_id' => $node?->id,
            'relay_node_name' => $node?->name,
        ]);
        $relay = RelaySession::where('uuid', $report['uuid'])->lockForUpdate()->firstOrFail();
        abort_unless($relay->relay_node_id === $node?->id && $relay->rustdesk_id === $report['id'], 422);
        $relay->fill([
            'conn_type' => ConnectionPath::sessionType((int) ($report['conn_type'] ?? 0)),
            'controller_ip' => $report['controller_ip'] ?? $relay->controller_ip,
            'device_ip' => $report['device_ip'] ?? $relay->device_ip,
            'started_at' => $relay->started_at ?? ConnectionPath::reportedTime($report['started_at'] ?? null) ?? now(),
        ]);
        if (isset($report['ended_at'])) {
            $ended = ConnectionPath::reportedTime($report['ended_at']) ?? now();
            if (! $relay->ended_at || $ended->gt($relay->ended_at)) {
                $relay->ended_at = $ended;
            }
        }
        if ($late) {
            // A delayed first report from a prior boot cannot reopen a session.
            $relay->ended_at ??= now();
        }
        $relay->bytes = max((int) $relay->bytes, (int) ($report['bytes'] ?? 0));
        $relay->save();
        ConnectionPath::linkRelay($relay);
    }
}
