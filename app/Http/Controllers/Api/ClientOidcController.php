<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\SerializesUsers;
use App\Http\Controllers\Controller;
use App\Models\ClientToken;
use App\Models\LoginLog;
use App\Models\OidcAuthRequest;
use App\Services\DeviceEnrollment;
use App\Services\DeviceTicket;
use App\Services\OidcException;
use App\Services\OidcService;
use App\Services\OidcUserResolver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SSO for the RustDesk client itself (PLAN D3, client half; spec §6–7).
 *
 * The stock client already speaks this — no client modification, no custom
 * build. It calls POST /api/oidc/auth, opens the returned URL in the system
 * browser, and polls GET /api/oidc/auth-query until a token comes back.
 *
 * Two contract details from docs/client-api.md that are easy to get wrong and
 * fatal when wrong:
 *
 *  - The Rust paths IGNORE the HTTP status and read only the body, so every
 *    outcome here is a 200 with a JSON body. Errors are signalled by an
 *    `error` string.
 *  - While the authorization is pending the body must be exactly
 *    `{"error": "No authed oidc is found"}`. That substring is what makes the
 *    client keep polling; any other string aborts the flow and is shown to
 *    the user.
 */
class ClientOidcController extends Controller
{
    use SerializesUsers;

    /** The client's "keep polling" sentinel — must match verbatim. */
    private const PENDING = 'No authed oidc is found';

    private const DISABLED = 'Single sign-on is not enabled on this server.';

    private const APPROVAL = 'oidc_client_approval';

    public function __construct(private readonly OidcService $oidc) {}

    /** POST /api/oidc/auth — spec §6. Start the flow, hand back a code + URL. */
    public function auth(Request $request): JsonResponse
    {
        if (! $this->oidc->isEnabled()) {
            return response()->json(['error' => self::DISABLED]);
        }

        $id = $request->input('id');
        $uuid = $request->input('uuid');
        $op = $request->input('op');
        $deviceInfo = $request->input('deviceInfo') ?? [];
        if (! $this->validIdentity($id, $uuid) || ! is_array($deviceInfo)
            || ($deviceInfo !== [] && array_is_list($deviceInfo))
            || ! $this->optionalString($op, 64)
            || ! $this->optionalString($deviceInfo['os'] ?? null, 255)
            || ! $this->optionalString($deviceInfo['name'] ?? null, 255)
            || ! $this->optionalString($deviceInfo['type'] ?? null, 32)) {
            return response()->json(['error' => DeviceEnrollment::INVALID_DEVICE]);
        }

        $pending = OidcAuthRequest::start([
            'id' => $id,
            'uuid' => $uuid,
            'os' => $deviceInfo['os'] ?? null,
            'name' => $deviceInfo['name'] ?? null,
            'type' => $deviceInfo['type'] ?? null,
        ], $op ?: null);

        try {
            $url = $this->oidc->buildAuthorizationUrl(
                route('login.oidc.client-callback'),
                $pending->state,
                $pending->nonce,
                $pending->verifier,
            );
        } catch (OidcException $e) {
            $pending->delete();
            Log::warning('OIDC: client sign-in could not start', ['error' => $e->getMessage()]);

            return response()->json(['error' => $e->getMessage()]);
        }

        // `url` must be absolute — the client parses it with url::Url.
        return response()->json(['code' => $pending->code, 'url' => $url]);
    }

    private function optionalString(mixed $value, int $limit): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= $limit);
    }

    private function validIdentity(mixed $id, mixed $uuid): bool
    {
        return ($id === null || is_string($id)) && ($uuid === null || is_string($uuid))
            && DeviceEnrollment::validIdentity($id, $uuid);
    }

    /** GET /api/oidc/auth-query — spec §7. Polled once a second for 180s. */
    public function authQuery(Request $request): JsonResponse
    {
        $code = $request->query('code');
        $id = $request->query('id');
        $uuid = $request->query('uuid');
        if (! is_string($code) || $code === '' || ! $this->validIdentity($id, $uuid)) {
            return $this->pending();
        }

        $pending = OidcAuthRequest::query()->where('code', $code)->first();

        // An unknown or expired code reads as "still pending" rather than a
        // hard error: a hard error would abort a client that is merely slow,
        // and it avoids confirming which codes exist.
        if (! $pending || $pending->isExpired() || ! $pending->belongsToDevice($id, $uuid)) {
            return $this->pending();
        }

        $disabled = ! $this->oidc->isEnabled();
        if (! $disabled && ! $pending->failure && ! $pending->isAuthorized()) {
            return $this->pending();
        }

        return DB::transaction(fn () => $this->claimResult($pending, $disabled), 3);
    }

    private function claimResult(OidcAuthRequest $pending, bool $disabled): JsonResponse
    {
        // A model delete can report success for an already deleted row. Only
        // the poll that actually removed this result may return its contents.
        $claimed = OidcAuthRequest::query()
            ->whereKey($pending->id)
            ->where('expires_at', '>', now())
            ->where('user_id', $pending->user_id)
            ->where('client_token_id', $pending->client_token_id)
            ->where('access_token', $pending->access_token)
            ->where('failure', $pending->failure)
            ->delete();
        if ($claimed !== 1) {
            return $this->pending();
        }

        // Retire only the undelivered credential owned by this winning poll.
        if ($disabled || ! $this->oidc->isEnabled()) {
            if ($pending->isAuthorized() && $pending->client_token_id !== null) {
                ClientToken::whereKey($pending->client_token_id)->where('user_id', $pending->user_id)->delete();
            }

            return response()->json(['error' => self::DISABLED]);
        }

        if ($pending->failure) {
            return response()->json(['error' => $pending->failure]);
        }

        // Disable, reset and force-logout may all happen between the browser
        // callback and this poll. Never hand out a stale credential.
        $user = $pending->user()->lockForUpdate()->first();
        $token = ClientToken::query()
            ->where('user_id', $pending->user_id)
            ->lockForUpdate()->find($pending->client_token_id);
        if (! $user || ! $user->is_active || $user->isSsoPending() || ! $token?->isValid()
            || ! $token->hasCurrentBinding() || ! $pending->belongsToDevice($token->device_id, $token->device_uuid)) {
            $token?->delete();

            return response()->json(['error' => 'That account is no longer available.']);
        }

        // A valid ciphertext must belong to this exact session. A stale key,
        // corrupt payload or swapped ciphertext cannot yield a credential.
        try {
            $plain = Crypt::decryptString($pending->access_token);
        } catch (DecryptException) {
            $plain = '';
        }
        if ($plain === '' || ! hash_equals((string) $token->token_hash, hash('sha256', $plain))) {
            $token->delete();

            return response()->json(['error' => 'That account is no longer available.']);
        }

        // AuthBody. `type` must be access_token for the client to persist it,
        // and user.info must be present or Rust deserialization fails and the
        // client silently hangs until its timeout.
        return response()->json([
            'access_token' => $plain,
            'type' => 'access_token',
            'tfa_type' => '',
            'secret' => '',
            'user' => $this->userPayload($user),
            ...DeviceTicket::forToken($token),
        ]);
    }

    /** Bind the identity to this browser. Only explicit approval may enroll the device. */
    public function browserCallback(Request $request, OidcUserResolver $resolver)
    {
        $state = $request->query('state');
        $code = $request->query('code', '');
        $error = $request->query('error', '');
        if (! is_string($state) || $state === '' || ! is_string($code) || ! is_string($error)
            || ($code === '' && $error === '')) {
            return $this->expired();
        }

        $pending = OidcAuthRequest::query()->where('state', $state)->first();

        if (! $pending || $pending->isExpired() || $pending->user_id !== null
            || $pending->authorized_at !== null || $pending->failure !== null) {
            return $this->expired();
        }

        if (! $this->oidc->isEnabled() || $error !== '') {
            return $this->fail($pending, __('messages.idp_rejected'));
        }

        try {
            $result = $this->oidc->exchangeCode(
                $code,
                route('login.oidc.client-callback'),
                $pending->verifier,
                $pending->nonce,
            );
        } catch (OidcException $e) {
            Log::warning('OIDC: client callback failed', ['error' => $e->getMessage()]);

            return $this->fail($pending, $e->getMessage());
        }

        // The operator can disable this provider during the network exchange.
        if (! $this->oidc->isEnabled()) {
            return $this->fail($pending, __('messages.idp_rejected'));
        }
        $outcome = $resolver->resolve($result['claims']);

        if ($outcome['status'] !== 'ok' || ! $outcome['user']) {
            $this->logAttempt($pending, null, false);

            return $this->fail($pending, $outcome['message']);
        }

        $user = $outcome['user'];
        if ($user->needsNewPassword()) {
            $this->logAttempt($pending, $user->username, false);

            return $this->fail($pending, __('messages.client_sign_in_denied'));
        }

        // Another callback can claim this state while we talk to the provider.
        if ($this->finishPending($pending, ['user_id' => $user->id]) !== 1) {
            return $this->expired();
        }
        $request->session()->put(self::APPROVAL, [
            'id' => $pending->id,
            'user_id' => $user->id,
            'browser_session_version' => $user->browser_session_version,
            'token' => Str::random(40),
        ]);

        return redirect()->route('login.oidc.client-approve');
    }

    public function showApproval(Request $request)
    {
        $approval = (array) $request->session()->get(self::APPROVAL);
        $pending = $this->awaitingApproval($approval);
        if (! $pending) {
            return $this->expired();
        }

        return $this->page('auth.oidc-client-approve', [
            'pending' => $pending,
            'token' => $approval['token'],
        ]);
    }

    private function awaitingApproval(array $approval): ?OidcAuthRequest
    {
        if (! isset($approval['id'], $approval['user_id'], $approval['browser_session_version'], $approval['token'])
            || ! $this->oidc->isEnabled()) {
            return null;
        }

        $pending = OidcAuthRequest::query()->with('user')
            ->where('user_id', $approval['user_id'])
            ->whereNull('authorized_at')->whereNull('failure')
            ->where('expires_at', '>', now())->find($approval['id']);
        $user = $pending?->user;
        if (! $user || ! $user->is_active || $user->isSsoPending() || $user->needsNewPassword()
            || $user->browser_session_version !== $approval['browser_session_version']) {
            return null;
        }

        return $pending;
    }

    public function approve(Request $request)
    {
        $approval = (array) $request->session()->get(self::APPROVAL);
        $token = $request->input('token');
        if (! isset($approval['token']) || ! is_string($token) || ! hash_equals($approval['token'], $token)) {
            return $this->expired();
        }
        $request->session()->forget(self::APPROVAL);
        $pending = $this->awaitingApproval($approval);
        if (! $pending) {
            return $this->expired();
        }
        $user = $pending->user;
        if ($request->input('decision') !== 'approve') {
            $this->logAttempt($pending, $user->username, false);

            return $this->fail($pending, __('messages.client_sign_in_denied'));
        }

        // Enrollment rechecks the original version with the user row locked.
        $sessionVersion = $approval['browser_session_version'];
        $completed = DB::transaction(function () use ($pending, $user, $sessionVersion) {
            if (! $this->oidc->isEnabled()
                || $this->finishPending($pending, ['authorized_at' => now()]) !== 1) {
                return false;
            }

            $issued = DeviceEnrollment::issueToken($user, [
                'id' => $pending->device_id,
                'uuid' => $pending->device_uuid,
                'os' => $pending->device_os,
                'name' => $pending->device_name,
                'type' => $pending->client_type,
            ], $sessionVersion);
            if ($issued === null) {
                OidcAuthRequest::whereKey($pending->id)->update(['failure' => DeviceEnrollment::INVALID_DEVICE]);
                $this->logAttempt($pending, $user->username, false);

                return null;
            }
            [$token, $plain] = $issued;
            // finishPending holds this row. Write both values on every
            // transaction retry without retaining dirty state in the model.
            OidcAuthRequest::whereKey($pending->id)->update([
                'client_token_id' => $token->id,
                'access_token' => Crypt::encryptString($plain),
            ]);
            $this->logAttempt($pending, $user->username, true);

            return true;
        }, 3);
        if ($completed === null) {
            return $this->page('auth.oidc-client-result', [
                'ok' => false,
                'message' => DeviceEnrollment::INVALID_DEVICE,
            ], 403);
        }
        if (! $completed) {
            return $this->expired();
        }

        return $this->page('auth.oidc-client-result', [
            'ok' => true,
            'message' => __('messages.signed_in_as', ['name' => $user->displayName()]),
        ]);
    }

    /** Record the failure for the poller, then show it in the browser. */
    private function fail(OidcAuthRequest $pending, string $message)
    {
        if ($this->finishPending($pending, ['failure' => $message]) !== 1) {
            return $this->expired();
        }

        return $this->page('auth.oidc-client-result', [
            'ok' => false,
            'message' => $message,
        ], 403);
    }

    private function finishPending(OidcAuthRequest $pending, array $attributes): int
    {
        return OidcAuthRequest::query()->whereKey($pending->id)
            ->where('user_id', $pending->user_id)
            ->whereNull('authorized_at')->whereNull('failure')
            ->where('expires_at', '>', now())
            ->update($attributes);
    }

    private function expired()
    {
        return $this->page('auth.oidc-client-result', [
            'ok' => false,
            'message' => __('messages.oidc_request_expired'),
        ], 400);
    }

    private function page(string $view, array $data, int $status = 200)
    {
        return response()->view($view, $data, $status, [
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function logAttempt(OidcAuthRequest $pending, ?string $username, bool $ok): void
    {
        LoginLog::create([
            'user_id' => $ok ? $pending->user_id : null,
            'username' => $username ?: 'sso',
            'client' => $pending->client_type ?: 'client',
            'device_id' => $pending->device_id,
            'device_os' => $pending->device_os,
            'ip' => request()->ip(),
            'successful' => $ok,
        ]);
    }

    private function pending(): JsonResponse
    {
        return response()->json(['error' => self::PENDING]);
    }
}
