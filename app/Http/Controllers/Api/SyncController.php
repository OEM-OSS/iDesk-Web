<?php

namespace App\Http\Controllers\Api;

use App\Console\Commands\CheckDeviceNotifications;
use App\Http\Controllers\Controller;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\Strategy;
use App\Services\AppriseNotifications;
use App\Services\DeviceEnrollment;
use App\Services\DeviceTicket;
use App\Support\DeviceId;
use App\Support\DeviceIntroductionLimit;
use App\Support\DeviceUuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SyncController extends Controller
{
    /**
     * POST /api/heartbeat — spec §8. Tokenless, fire-and-forget.
     *
     * Response keys (all optional): `sysinfo` (presence forces re-upload),
     * `disconnect` (conn ids to close), `modified_at` + `strategy` (PLAN C3).
     */
    public function heartbeat(Request $request)
    {
        $id = DeviceId::fromInput($request->input('id'));
        $uuid = DeviceUuid::fromInput($request->input('uuid'));

        if ($id === '' || $uuid === null) {
            return response()->json((object) []);
        }

        $device = Device::withTrashed()->where('rustdesk_id', $id)->first();

        // Unknown device: ask it to introduce itself via /api/sysinfo.
        if ($device === null) {
            if (! DeviceIntroductionLimit::allows($request->ip(), $id)) {
                return response()->json((object) []);
            }

            return response()->json(['sysinfo' => 1]);
        }

        // Recycled devices and mismatched senders get no state or commands.
        if (! DeviceUuid::bindForSync($device, $uuid)) {
            return response()->json((object) []);
        }

        $update = [
            'last_online_at' => now(),
            'last_online_ip' => $request->ip(),
        ];

        $device->forceFill($update)->saveQuietly();
        CheckDeviceNotifications::reportOnline($device, app(AppriseNotifications::class));

        $response = [];

        // Device row exists but has never sent inventory — request it.
        if ($device->hostname === null || $device->hostname === '') {
            $response['sysinfo'] = 1;
        }

        // Reconcile Active sessions against what the device says is actually
        // live (issue #10). Until now a session was only ever closed by the
        // client posting action=close on the audit endpoint, so any end that
        // skipped that post — reboot, crash, network drop, service stopped —
        // left the row open forever and the console showed it as Active.
        //
        // `conns` is the device's own list of live incoming connections and is
        // authoritative. It is OMITTED ENTIRELY when empty (docs/client-api.md
        // §8), so the absent case is the important one: it means "nothing is
        // live here", which is exactly what a rebooted machine reports.
        $live = array_map('intval', (array) $request->input('conns', []));
        AuditConnection::reconcileFor($id, $live);

        // Operator-requested session termination (docs/client-api.md §8). The
        // client closes each listed connection; this is the only channel the
        // console has for reaching a live session, which runs peer-to-peer and
        // never touches this API otherwise.
        $disconnect = AuditConnection::pendingDisconnectsFor($id);
        if ($disconnect !== []) {
            $response['disconnect'] = $disconnect;
        }

        // Strategy push (PLAN C3, wire contract docs/strategy-protocol.md).
        // `modified_at` is the version token the device echoed back to us; it is
        // an opaque i64 the client never interprets, so change detection is
        // entirely ours. deliveryFor() returns null whenever there is nothing to
        // say — which is what keeps this response byte-identical to the
        // pre-strategy one for every device that has no policy.
        $delivery = Strategy::deliveryFor($device, (int) $request->input('modified_at', 0));
        if ($delivery !== null) {
            $response['modified_at'] = $delivery['modified_at'];
            $response['strategy'] = $delivery['strategy'];
        }

        // Case-insensitive database collations can resolve another spelling of the ID.
        $ticket = $device->rustdesk_id === $id
            ? DeviceTicket::issue($device, $uuid, $request->input('dt_exp'))
            : [];

        return response()->json((object) ($response + $ticket));
    }

    /**
     * POST /api/sysinfo — spec §9. Tokenless. Plain-text response strings
     * are exact: SYSINFO_UPDATED | ID_NOT_FOUND. Excess introductions
     * receive the same empty object as a suppressed heartbeat.
     */
    public function sysinfo(Request $request): Response|JsonResponse
    {
        $id = DeviceId::fromInput($request->input('id'));
        $uuid = DeviceUuid::fromInput($request->input('uuid'));

        if ($id === '') {
            return response('ID_NOT_FOUND');
        }

        if ($uuid === null) {
            return response('SYSINFO_UPDATED');
        }

        $attributes = [
            'last_online_at' => now(),
            'last_online_ip' => $request->ip(),
        ];
        foreach (['cpu', 'memory', 'os', 'hostname', 'username', 'version'] as $field) {
            $value = $request->input($field);
            $attributes[$field] = is_scalar($value)
                ? mb_substr((string) $value, 0, $field === 'version' ? 32 : 255)
                : '';
        }

        $device = Device::withTrashed()->where('rustdesk_id', $id)->first();
        if ($device === null) {
            // Sysinfo can arrive without a preceding heartbeat.
            $pending = Device::approvalGateEnabled();
            if (! DeviceIntroductionLimit::allows($request->ip(), $id, $pending)) {
                return response()->json((object) []);
            }

            $initial = $attributes;
            // Deployment approval gate (PLAN B3): when enabled, a first-seen
            // id+uuid is quarantined as 'pending' — registered but excluded from
            // scoping/address books/group tab/device list until an operator
            // approves it on the Devices → Pending tab. The plain-text ack stays
            // identical so the client sees no difference.
            $initial['status'] = $pending ? Device::STATUS_PENDING : Device::STATUS_ACTIVE;

            // Where the device FIRST appeared from — set here and never on
            // update, so later heartbeats cannot rewrite history (issue #46).
            $initial['registered_ip'] = $attributes['last_online_ip'];
            $initial['uuid'] = $uuid;

            // If a concurrent insert wins, validate its binding below.
            $device = Device::withTrashed()->createOrFirst(['rustdesk_id' => $id], DeviceEnrollment::defaultsForNew($initial));
        }

        if ($device->wasRecentlyCreated) {
            // The client may already be signed in to this console (the user
            // signed in before the first heartbeat landed): that counts as
            // approval when the setting says so (issue #95).
            DeviceEnrollment::approveIfSignedIn($device);

            if ($device->isPending()) {
                app(AppriseNotifications::class)->sendAfterResponse(
                    'device.pending_approval',
                    'Device pending approval',
                    CheckDeviceNotifications::deviceLabel($device).' is awaiting approval.',
                    'device:'.$device->rustdesk_id,
                    $device,
                );
            }
        } elseif (DeviceUuid::bindForSync($device, $uuid)) {
            $device->update($attributes);
            CheckDeviceNotifications::reportOnline($device, app(AppriseNotifications::class));
        }

        return response('SYSINFO_UPDATED');
    }
}
