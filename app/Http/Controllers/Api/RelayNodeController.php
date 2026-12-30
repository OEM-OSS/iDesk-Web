<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RelayNode;
use App\Models\RelaySession;
use App\Services\RelayNodeManager;
use App\Services\RelayPool;
use App\Services\RelayRuntime;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RelayNodeController extends Controller
{
    private function bootId(Request $request, bool $required = false): ?string
    {
        $boot = $request->header('X-IDesk-Boot-Id');
        if ($boot !== null || $required) {
            abort_unless(is_string($boot) && Str::isUuid($boot)
                && $boot !== '00000000-0000-0000-0000-000000000000', 422);
        }

        return $boot;
    }

    public function register(Request $request, RelayNodeManager $manager): Response
    {
        $data = $request->validate([
            'node_uid' => ['required', 'uuid'],
            'instance_uid' => ['required', 'uuid'],
            'version' => ['required', 'string', 'max:64'],
            'platform' => ['required', 'string', 'max:64'],
            'listen_host' => ['required', 'ip'],
            'listen_port' => ['required', 'integer', 'between:1,65533'],
            'ws_listen_port' => ['required', 'integer', 'between:3,65535'],
            'key_fingerprint' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
            'applied_version' => ['nullable', 'integer', 'min:0'],
            'registration_protocol' => ['sometimes', 'integer', 'in:1'],
        ]);
        /** @var RelayNode $node */
        $node = $request->attributes->get('authenticated_relay');
        $credential = $node->credential;
        $instance = $data['instance_uid'];
        abort_unless($node->node_uid === $data['node_uid'], 403);
        abort_if(($credential->instance_uid && $credential->instance_uid !== $instance)
            || $request->header('X-IDesk-Instance', $instance) !== $instance, 409);
        $key = $manager->fingerprint();
        abort_unless($key, 503);
        // VerifyRelayNode holds the pool, node and credential locks. Token reset
        // explicitly clears both the instance binding and the stored pin.
        abort_if(($node->key_fingerprint !== null && ! hash_equals($node->key_fingerprint, $key))
            || ($credential->instance_uid && $node->key_fingerprint === null && ! isset($data['key_fingerprint']))
            || (isset($data['key_fingerprint']) && ! hash_equals($key, $data['key_fingerprint'])),
            409, __('relays.key_conflict'));
        abort_if((int) $data['listen_port'] !== $node->listen_port
            || (int) $data['ws_listen_port'] !== $node->listen_port + 2
            || ($node->listen_host && inet_pton($data['listen_host']) !== inet_pton($node->listen_host)), 422);

        $ordered = isset($data['registration_protocol']);
        $boot = $this->bootId($request, $ordered || $request->header('X-IDesk-Heartbeat-Capability') === '1');
        // A timed-out POST can reach this lock after a replacement has registered.
        // Never let an unversioned request take back an upgraded credential.
        $revision = $credential->registration_revision;
        if ($ordered || $revision !== null) {
            $expected = $request->header('X-IDesk-Registration-Revision');
            if (! $ordered || $expected === null) {
                return response()->noContent(428, [
                    'Cache-Control' => 'private, no-store',
                    'X-IDesk-Registration-Revision' => $revision ?? '0',
                ]);
            }
            if ($expected !== ($revision ?? '0')) {
                return response()->noContent(412, ['Cache-Control' => 'private, no-store']);
            }
            // Advance even on a retry of the same boot. The boot ID can repeat.
            $credential->registration_revision = (string) Str::uuid();
        }
        // Registration and reports serialize on this node. All still-open
        // rows predate the new boot. A retry of the same boot leaves them alone.
        if ($boot !== null && $boot !== $credential->boot_id) {
            RelaySession::where('relay_node_id', $node->id)->whereNull('ended_at')
                ->update(['ended_at' => now()]);
        }
        $credential->instance_uid = $instance;
        $credential->boot_id = $boot;
        $credential->last_used_at = now();
        if ($boot !== null) {
            $credential->reports_boot_id = $request->header('X-IDesk-Session-Boot-Capability') === '1';
        }
        $credential->save();
        $node->key_fingerprint ??= $key;
        $node->registered_at ??= now();
        $node->offered_version = $node->config_version;
        $node->server_version = $data['version'];
        $node->save();
        if ($boot !== null) {
            app(RelayRuntime::class)->registered($node);
        }

        // The configuration GET after binding both sockets confirms admission.
        return response()->json($manager->configuration($node))
            ->header('Cache-Control', 'private, no-store')->header('X-IDesk-Heartbeat', '1');
    }

    public function config(Request $request, RelayNodeManager $manager, RelayPool $pool): Response
    {
        /** @var RelayNode $node */
        $node = $request->attributes->get('authenticated_relay');
        $fingerprint = $manager->fingerprint();
        abort_unless($fingerprint, 503);
        abort_unless(($node->key_fingerprint === null || hash_equals($node->key_fingerprint, $fingerprint))
            && hash_equals($fingerprint, (string) $request->header('X-IDesk-Key-Fingerprint')),
            409, __('relays.key_conflict'));
        // VerifyRelayNode holds the same credential lock as registration. Older
        // relays omit the GET header, and a live console upgrade may lack a binding.
        $boot = $this->bootId($request);
        $bound = $node->credential->boot_id;
        if ($boot !== null && $bound !== null && ! hash_equals($bound, $boot)) {
            return response()->json(['error' => 'boot-superseded'], 409, ['X-IDesk-Boot-Superseded' => '1']);
        }
        $version = filter_var($request->header('X-IDesk-Applied-Version'), FILTER_VALIDATE_INT);
        abort_if($version === false || $version < 0 || $version > $node->config_version, 422);
        $wasConfirmed = $node->applied_version && $node->key_fingerprint === $fingerprint;
        $node->credential->last_used_at = now();
        $node->credential->save();
        $node->last_sync_at = $node->credential->last_used_at;
        $current = $version === $node->config_version;
        // Re-admission requires confirmation of the new version even with a retained pin.
        $node->applied_version = $current || $wasConfirmed ? $version : null;
        if ($current) {
            $node->key_fingerprint = $fingerprint;
        }
        // The first request to receive a new version can only report errors
        // from the previous one. Later retries may report failed application.
        if (! $request->hasHeader('X-IDesk-Node-Error')) {
            if ($current) {
                $node->last_error = null;
            }
        } elseif ($current || $node->offered_version === $node->config_version) {
            $error = $request->header('X-IDesk-Node-Error');
            $node->last_error = in_array($error, [
                'unavailable', 'access-denied', 'identity-conflict', 'restart-required',
                'invalid-config', 'storage-failure', 'rate-limited',
            ], true) ? $error : 'unknown';
        }
        $node->offered_version = $node->config_version;
        $node->save();
        if ($wasConfirmed !== ($node->applied_version > 0 && $node->key_fingerprint === $fingerprint)) {
            $pool->bump();
        }

        $response = response()->json($manager->configuration($node))
            ->header('Cache-Control', 'private, no-cache')->setEtag('node-'.$node->config_version);
        if ($current) {
            $response->isNotModified($request);
        }

        return $response->header('X-IDesk-Heartbeat', '1');
    }
}
