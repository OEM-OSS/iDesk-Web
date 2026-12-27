<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AddressBookEntry;
use App\Models\ClientToken;
use App\Models\Device;
use App\Services\BookAccess;
use Illuminate\Cache\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A reference is a short-lived selector, never an authentication token.
 * Cache at most eight pending references per login, outside business backups.
 */
final class BookConnectionController extends Controller
{
    private const TTL = 60;

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:100'],
            'guid' => ['required', 'uuid'],
        ]);
        $token = $this->boundSession($request);
        [$entry, $rights] = BookAccess::connection($token->user, $data['guid'], $data['id']);
        $grant = bin2hex(random_bytes(32));
        $expires = now()->timestamp + self::TTL;
        $row = [
            'guid' => $data['guid'],
            'id' => $data['id'],
            'expires' => $expires,
            'binding' => $this->binding($token, $entry, $rights),
        ];
        $this->pending($token, $grant, $row);
        BookAccess::record($token->user, $entry, 'native');

        return response()->json(['grant' => $grant, 'expires_in' => self::TTL])
            ->header('Cache-Control', 'no-store, private');
    }

    public function credential(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:100'],
            'grant' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'salt' => BookAccess::CHALLENGE_RULES,
            'challenge' => BookAccess::CHALLENGE_RULES,
            'use_credential' => ['sometimes', 'boolean'],
        ]);
        $token = $this->boundSession($request);
        // Consume before any use, including rejected attempts. Never accept a
        // caller-supplied book or fall back to another book for this device.
        $row = $this->pending($token, $data['grant']);
        abort_unless($row && $row['id'] === $data['id'], 409);

        [$entry, $rights] = BookAccess::connection($token->user, $row['guid'], $row['id']);
        abort_unless(hash_equals($row['binding'], $this->binding($token, $entry, $rights)), 409);
        $proof = $rights['can_use_credential'] && ($data['use_credential'] ?? true)
            ? BookAccess::answer($token->user, $entry, $data['salt'], $data['challenge'], 'native')
            : null;

        return response()->json(['proof' => $proof])->header('Cache-Control', 'no-store, private');
    }

    private function boundSession(Request $request): ClientToken
    {
        $token = ClientToken::with(['user', 'device'])->where('token', (string) $request->bearerToken())->first();
        abort_unless($token && hash_equals($token->token, (string) $request->bearerToken())
            && $token->isValid() && $token->user?->is_active && ! $token->user->isSsoPending(), 401);
        abort_unless($token->matchesDevice($token->device)
            && $token->device->status === Device::STATUS_ACTIVE && ! $token->device->isIncomingOnly(), 403);

        return $token;
    }

    private function binding(ClientToken $token, AddressBookEntry $entry, array $rights): string
    {
        $book = $entry->addressBook;

        return hash('sha256', serialize([
            $token->user_id, $token->user->account_uid, $token->user->browser_session_version,
            $token->device->id, $token->device_uuid, $token->id, $book->guid, $book->owner_user_id,
            $entry->id, $entry->device_id, $entry->device->uuid, $entry->rustdesk_id,
            $entry->password_enc, $book->default_password_enc, $rights,
        ]));
    }

    /** Atomic issue/consume. A cache flush or a failed write denies use. */
    private function pending(ClientToken $token, string $grant, ?array $issue = null): ?array
    {
        /** @var Repository $cache */
        $cache = Cache::store('file');
        $key = 'book:pending:'.hash('sha256', $token->token);
        $index = hash('sha256', $grant);
        $lock = $cache->lock($key.':lock', 5);
        abort_unless($lock->get(), 429);
        try {
            $now = now()->timestamp;
            $rows = array_filter($cache->get($key, []), fn ($row) => $row['expires'] > $now);
            $found = $rows[$index] ?? null;
            if ($issue !== null) {
                $rows[$index] = $issue;
                $rows = array_slice($rows, -8, null, true);
            } elseif ($found === null) {
                return null;
            } else {
                unset($rows[$index]);
            }
            abort_unless($cache->put($key, $rows, self::TTL), 503);

            return $found;
        } finally {
            $lock->release();
        }
    }
}
