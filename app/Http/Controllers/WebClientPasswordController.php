<?php

namespace App\Http\Controllers;

use App\Services\BookAccess;
use App\Services\WebClientAddressBookPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /webclient/address-book-password — the web client's sign-in with a
 * password from an address book (see WebClientAddressBookPassword).
 *
 * Called by the session worker the moment the device sends its login
 * challenge, with the device's salt. It sits in the web middleware group, so
 * it needs the console session cookie and the page's CSRF token: a request
 * from another site, or a URL pasted anywhere, gets nothing. Nothing secret
 * travels in the URL, and the answer is marked no-store.
 *
 * Every answer that hands out a value is written to the console audit log —
 * who, which device, which book — and the value itself never is.
 */
class WebClientPasswordController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(WebClientAddressBookPassword::enabled(), 404);

        $data = $request->validate([
            'id' => ['required', 'string', 'max:100'],
            'book' => ['sometimes', 'uuid'],
            'salt' => BookAccess::CHALLENGE_RULES,
            'challenge' => BookAccess::CHALLENGE_RULES,
        ]);

        $user = $request->user()->fresh();
        abort_unless($user?->is_active && ! $user->isSsoPending(), 403);
        $peerId = (string) preg_replace('/\s+/', '', $data['id']);

        $entry = WebClientAddressBookPassword::entryFor($user, $peerId, $data['book'] ?? null);
        $proof = $entry ? BookAccess::answer($user, $entry, $data['salt'], $data['challenge'], 'web') : null;
        if ($proof === null) {
            return $this->noStore(response()->json(['error' => 'No address book password for this device'], 404));
        }

        return $this->noStore(response()->json(['proof' => $proof]));
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        return $response->header('Cache-Control', 'no-store, private');
    }
}
