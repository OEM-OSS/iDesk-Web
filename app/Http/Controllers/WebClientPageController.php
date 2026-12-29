<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Services\BookAccess;
use App\Services\RelayPool;
use App\Services\ServerLink;
use App\Services\WebClientAddressBookPassword;
use App\Support\IceServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WebClientPageController extends Controller
{
    private function viewer(Request $request): User
    {
        $user = $request->user()?->fresh();
        abort_unless($user?->is_active && ! $user->isSsoPending()
            && ($user->consoleAllows('device') || $user->consoleAllows('address_book')), 403);

        return $user;
    }

    /**
     * Full-screen native web client page. WebSocket endpoints come from
     * explicit config when set, otherwise from the address this console is
     * served on — /ws/id and /ws/relay are bridged on that same origin.
     */
    public function show(Request $request): View
    {
        [$wsIdUrl] = self::wsUrls($request);

        $user = $this->viewer($request);

        // The web client's own strings: the active language over English, so a
        // key missing from a translation still shows readable text.
        $messages = array_replace(
            (array) trans('webclient', [], 'en'),
            (array) trans('webclient'),
        );

        $peerId = (string) $request->query('id', '');
        $guid = $request->query('book');
        $target = (string) preg_replace('/\s+/', '', $peerId);
        if ($guid !== null) {
            abort_unless($user->consoleAllows('address_book') && is_string($guid) && strlen($guid) <= 64, 403);
            [$entry] = BookAccess::connection($user, $guid, $target);
            BookAccess::record($user, $entry, 'web');
        }

        // Address-book sign-in (WebClientAddressBookPassword): the page learns
        // only where to ask and whether this device has a usable entry, so it
        // can connect without a prompt. The password stays on the server.
        $addressBook = WebClientAddressBookPassword::enabled() ? [
            'url' => route('webclient.address-book-password', [], false),
            'csrfToken' => csrf_token(),
            'available' => WebClientAddressBookPassword::entryFor($user, $target, $guid) !== null,
            'book' => $guid,
        ] : null;

        return view('webclient', [
            'messages' => $messages,
            'peerId' => $peerId,
            'serverKeyB64' => Setting::server('public_key'),
            'wsIdUrl' => $wsIdUrl,
            'relayRoute' => self::relayRoute($request),
            'myId' => 'web-'.$user->id,
            'accountUid' => $user->account_uid,
            'myName' => $user->name ?: ($user->username ?? config('app.name', 'iDesk')),
            // Lets the ID server tell this page from an unknown device when
            // only approved devices may connect (docs/server-link.md).
            'signalToken' => ServerLink::webTicket($user),
            // RustDesk 1.5 WebRTC: null when the console has it off.
            'webrtc' => IceServers::forWebClient(),
            'addressBook' => $addressBook,
            'bookGuid' => $guid,
        ]);
    }

    /** A stale page must never start a connection as a different account. */
    public function ticket(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($request->input('my_id') === 'web-'.$user->id, 403);

        if ($request->has('book')) {
            $data = $request->validate(['book' => ['required', 'uuid'], 'id' => ['required', 'string', 'max:100']]);
            abort_unless($user->consoleAllows('address_book'), 403);
            BookAccess::connection($user, $data['book'], $data['id']);
        }

        return response()->json(['signal_token' => ServerLink::webTicket($user)] + self::relayRoute($request))
            ->header('Cache-Control', 'no-store');
    }

    /** Only an unmanaged installation may fall back to the legacy bridge. */
    public static function relayRoute(Request $request): array
    {
        [$candidates, $route] = app(RelayPool::class)->browserSnapshot();

        return [
            'relay_candidates' => $candidates['nodes'],
            'relay_candidate_version' => $candidates['pool_version'],
        ] + ($route ?? [
            'ws_relay_url' => self::wsUrls($request)[1],
            'relay_node_uid' => null,
            'relay_server' => null,
            'relay_pool_version' => null,
        ]);
    }

    /**
     * The ID-server and relay WebSocket URLs the browser dials. Share links
     * (ShareController) use the same ones.
     *
     * @return array{0: string, 1: string}
     */
    public static function wsUrls(Request $request): array
    {
        $wsIdUrl = config('idesk.ws_id_url');
        $wsRelayUrl = config('idesk.ws_relay_url');

        if (! $wsIdUrl || ! $wsRelayUrl) {
            $base = self::wsBase($request);
            $wsIdUrl = $wsIdUrl ?: ($base ? "{$base}/ws/id" : '');
            $wsRelayUrl = $wsRelayUrl ?: ($base ? "{$base}/ws/relay" : '');
        }

        return [(string) $wsIdUrl, (string) $wsRelayUrl];
    }

    /**
     * WebSocket origin for the bridge, e.g. "ws://10.0.0.5:8080".
     *
     * Taken from APP_URL, which is what the deployment declares as its public
     * address and what drives the ID server and relay too; the current request
     * covers a missing or unparseable one. Both the scheme and the port carry
     * over: this used to be hardcoded to wss on an implicit 443, which broke
     * every install not behind TLS on the default port (#23).
     */
    private static function wsBase(Request $request): string
    {
        $parts = parse_url(trim((string) config('app.url')));

        if (! is_array($parts) || empty($parts['host'])) {
            $parts = parse_url($request->getSchemeAndHttpHost());
        }

        if (! is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $secure = ($parts['scheme'] ?? 'http') === 'https';
        $scheme = $secure ? 'wss' : 'ws';
        $port = $parts['port'] ?? null;

        // A default port is implied by the scheme; anything else has to be
        // spelled out or the browser dials 80/443.
        if ($port === ($secure ? 443 : 80)) {
            $port = null;
        }

        return $scheme.'://'.$parts['host'].($port ? ':'.$port : '');
    }
}
