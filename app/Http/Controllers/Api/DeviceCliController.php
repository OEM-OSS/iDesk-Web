<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\AddressBookRule;
use App\Models\ApiToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Strategy;
use App\Models\Tag;
use App\Models\User;
use App\Services\DeviceEnrollment;
use App\Services\DeviceOwnership;
use App\Support\DeviceId;
use App\Support\DeviceUuid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RustDesk client `--assign` support (PLAN B2).
 *
 * The official client posts to `POST {api-server}/api/devices/cli` with a
 * Bearer API token (from B1's `api_tokens`, guard `auth:api-token`). The device
 * is matched/upserted by the posting client's own `id`+`uuid` in the body — NOT
 * a URL param — per docs/assign-protocol.md.
 *
 * Response convention (client `src/core_main.rs:631-641`): the client is
 * lenient — an EMPTY 200 body means success ("Done!"); any non-empty body is
 * printed verbatim, so errors return a short human-readable message.
 *
 * Permissions: the base assign needs a Device rw token (enforced by the
 * `api-token-can:device,rw` route middleware). Any `address_book_*` field
 * additionally needs address_book rw, and `strategy_name` additionally needs
 * strategy rw and a super-admin owner. The route middleware can only ask
 * one question and this endpoint reaches into three areas.
 */
class DeviceCliController extends Controller
{
    /** Assign flags that, if present, make the request actionable. */
    private const ASSIGN_FLAGS = [
        'user_name',
        'strategy_name',
        'address_book_name',
        'address_book_guid',
        'device_group_name',
        'note',
        'device_username',
        'device_name',
    ];

    /** Address-book sub-fields that require an address_book rw token. */
    private const AB_FIELDS = [
        'address_book_name',
        'address_book_guid',
        'address_book_tag',
        'address_book_alias',
        'address_book_password',
        'address_book_note',
    ];

    public function assign(Request $request): Response
    {
        $actor = $request->attributes->get('api_token')?->user;
        if ($request->has('strategy_name') && ! $actor?->is_admin) {
            return $this->message('Only a super-admin can assign a strategy.', 403);
        }

        $id = trim(DeviceId::fromInput($request->input('id')));
        $uuid = trim(DeviceUuid::fromInput($request->input('uuid')) ?? '');

        if ($id === '' || $uuid === '') {
            return $this->message('id and uuid are required.', 400);
        }

        // At least one recognized assign flag must be present (the client
        // enforces this too — src/core_main.rs:581-599).
        foreach (array_unique([...self::ASSIGN_FLAGS, ...self::AB_FIELDS]) as $field) {
            $value = $request->input($field);
            if ($value !== null && ! is_string($value)) {
                return $this->message("{$field} must be a string.", 400);
            }
        }
        $hasFlag = false;
        foreach (self::ASSIGN_FLAGS as $flag) {
            if ($request->filled($flag)) {
                $hasFlag = true;
                break;
            }
        }
        if (! $hasFlag) {
            return $this->message('No assignment parameters provided.', 400);
        }

        // Address-book fields require an address_book rw token on top of the
        // Device rw already enforced by the route middleware.
        $usesAb = false;
        foreach (self::AB_FIELDS as $field) {
            if ($request->filled($field)) {
                $usesAb = true;
                break;
            }
        }
        if ($usesAb && ! $this->tokenAllows($request, 'address_book')) {
            return $this->message("Token lacks 'rw' permission on 'address_book'.", 403);
        }
        $byGuid = $request->filled('address_book_guid');
        if ($usesAb && ($request->filled('address_book_name') === $byGuid
            || ! is_string($request->input($byGuid ? 'address_book_guid' : 'address_book_name'))
            || ($byGuid && ! Str::isUuid($request->input('address_book_guid'))))) {
            return $this->message('Specify exactly one address_book_name or address_book_guid.', 400);
        }

        // Same reasoning for `strategy_name`: pushing a policy is a strategy
        // write, and it is the highest-precedence one there is (see below). A
        // token scoped `strategy: none` must not be able to do it just because
        // it may also write devices — the automation API has no other strategy
        // route, so this check is the only place that permission is read.
        if ($request->filled('strategy_name') && ! $this->tokenAllows($request, 'strategy')) {
            return $this->message("Token lacks 'rw' permission on 'strategy'.", 403);
        }

        try {
            return DB::transaction(fn () => $this->applyAssignment($request, $id, $uuid), 3);
        } catch (UniqueConstraintViolationException) {
            // Another registration may have won the same device ID.
            return $this->message('Assignment conflict. Refresh and retry.', 409);
        }
    }

    private function applyAssignment(Request $request, string $id, string $uuid): Response
    {
        // Resolve the named user / device group up front so a bad name fails the
        // whole request before we mutate anything.
        $userChange = null;
        if ($request->filled('user_name')) {
            $user = User::where('username', $request->input('user_name'))
                ->where('is_active', true)->lockForUpdate()->first();
            if (! $user || $user->isSsoPending()) {
                return $this->message("User '".$request->input('user_name')."' not found.", 404);
            }
            $userChange = $user->id;
        }

        $groupChange = null;
        if ($request->filled('device_group_name')) {
            $group = DeviceGroup::where('name', $request->input('device_group_name'))->first();
            if (! $group) {
                return $this->message("Device group '".$request->input('device_group_name')."' not found.", 404);
            }
            $groupChange = $group->id;
        }

        // A named strategy becomes a DEVICE-level assignment (the highest
        // precedence level), which is what `--strategy_name` means at
        // enrollment: this machine gets this policy regardless of who owns it.
        $strategyChange = null;
        if ($request->filled('strategy_name')) {
            $strategy = Strategy::where('name', $request->input('strategy_name'))->first();
            if (! $strategy) {
                return $this->message("Strategy '".$request->input('strategy_name')."' not found.", 404);
            }
            $strategyChange = $strategy->id;
        }

        // Resolve the address book (if any) before mutating.
        $actor = $request->attributes->get('api_token')->user;
        $book = null;
        $bookPermission = 0;
        if ($request->filled('address_book_name') || $request->filled('address_book_guid')) {
            $column = $request->filled('address_book_guid') ? 'guid' : 'name';
            $matches = AddressBook::where($column, $request->input('address_book_'.$column))
                ->where('is_personal', false)->orderBy('id')->lockForUpdate()->get();
            if ($matches->isEmpty()) {
                return $this->message('Address book not found.', 404);
            }
            foreach ($matches as $candidate) {
                $permission = $candidate->permissionFor($actor);
                if ($permission < AddressBookRule::PERM_READ_WRITE) {
                    continue;
                }
                if ($book !== null) {
                    return $this->message('Ambiguous address book name. Specify address_book_guid.', 409);
                }
                $book = $candidate;
                $bookPermission = $permission;
            }
            if (! $book) {
                return $this->message('Address book outside your scope.', 403);
            }
            if ($request->filled('address_book_password')) {
                $book->assertCredentialManager($actor);
            }
        }

        // Match/upsert the device on the posting client's identity. `rustdesk_id`
        // is the unique registered identifier in our schema, so it is the match
        // key; `uuid` is stored/refreshed alongside it (a reinstall can rotate
        // the machine uuid while keeping the same id).
        $device = Device::withTrashed()->where('rustdesk_id', $id)->lockForUpdate()->first();
        if (! $device && $groupChange === null) {
            $groupChange = DeviceEnrollment::defaultGroup()?->id;
        }
        if (! $actor->is_admin && (
            ($device && (! Device::ownershipVisibleTo($actor)->whereKey($device->id)->exists()
                || ! DeviceUuid::matches($device->uuid, $uuid)))
            || ($groupChange !== null && $groupChange !== $device?->device_group_id && ! in_array($groupChange, $actor->accessibleDeviceGroupIds(), true))
            || ($userChange !== null && $userChange !== ($device ? $device->user_id : $actor->id))
            || (! $device && $userChange !== $actor->id && $groupChange === null)
        )) {
            return $this->message('Device assignment outside your scope.', 403);
        }
        if ($device?->trashed()) {
            return $this->message('Device is in the recycle bin. Restore it before assigning.', 409);
        }

        // Reusing a tag edits an entry. Creating one manages the book itself.
        // Resolve it before saving the device: returning an error commits the transaction.
        $tag = null;
        if ($book && $request->filled('address_book_tag')) {
            $name = $request->input('address_book_tag');
            if (! is_string($name) || mb_strlen($name) > 64) {
                return $this->message('Address book tag must be a string of at most 64 characters.', 400);
            }
            $tag = $book->tags()->where('name', $name)->lockForUpdate()->first();
            if (! $tag) {
                if ($bookPermission < AddressBookRule::PERM_FULL) {
                    return $this->message('Creating an address book tag requires full control.', 403);
                }
                $tag = $book->tags()->create(['name' => $name]);
            }
        }

        $isNew = $device === null;
        if ($isNew) {
            $device = new Device(['rustdesk_id' => $id, 'can_initiate' => ! DeviceEnrollment::newDevicesIncomingOnly()]);
        }
        $priorOwner = $device->user_id;
        $device->uuid = $uuid;

        // A deploy/assign carrying a Device rw token is an authenticated,
        // pre-approved registration (PLAN B3): it registers active regardless of
        // the approval gate, and approves any device the gate had quarantined.
        $device->status = Device::STATUS_ACTIVE;

        if ($userChange !== null) {
            $device->user_id = $userChange;
        }
        if ($groupChange !== null) {
            $device->device_group_id = $groupChange;
        }
        if ($request->filled('note')) {
            $device->note = (string) $request->input('note');
        }
        // Display overrides (NOT identifiers).
        if ($request->filled('device_name')) {
            $device->hostname = (string) $request->input('device_name');
        }
        if ($request->filled('device_username')) {
            $device->username = (string) $request->input('device_username');
        }

        $device->saveOrFail();
        DeviceOwnership::record($device, $priorOwner, $actor, 'explicit deployment');

        // Add / update the address-book entry for this device.
        if ($book !== null) {
            $this->applyAddressBook($request, $book, $device, $tag);
        }

        if ($strategyChange !== null) {
            Strategy::assignTo(Strategy::LEVEL_DEVICE, (int) $device->id, $strategyChange);
        }

        ConsoleAudit::record(
            'device.assign',
            ($isNew ? 'Registered and assigned' : 'Assigned').' device '.$device->rustdesk_id.' via --assign (API)',
            'device',
            $device->rustdesk_id,
        );

        // Empty 200 body → client prints "Done!".
        return response('', 200);
    }

    /**
     * Upsert the device as a peer in the given address book, applying the
     * address_book_* display fields.
     */
    private function applyAddressBook(Request $request, AddressBook $book, Device $device, ?Tag $tag): void
    {
        $entry = AddressBookEntry::firstOrNew([
            'address_book_id' => $book->id,
            'rustdesk_id' => $device->rustdesk_id,
        ]);

        abort_unless($entry->exists || $book->canAttach($request->attributes->get('api_token')->user), 403);
        $entry->hostname = $device->hostname;
        $entry->platform = $device->clientPlatform();
        $entry->username = $device->username;

        if ($request->filled('address_book_alias')) {
            $entry->alias = (string) $request->input('address_book_alias');
        }
        if ($request->filled('address_book_note')) {
            $entry->note = AddressBookEntry::cleanNote($request->input('address_book_note'));
        }
        if ($request->filled('address_book_password')) {
            $entry->password_enc = Crypt::encryptString((string) $request->input('address_book_password'));
        }
        if ($tag !== null) {
            $tagIds = $entry->tag_ids ?? [];
            if (! in_array($tag->id, $tagIds, true)) {
                $tagIds[] = $tag->id;
            }
            $entry->tag_ids = $tagIds;
        }

        $entry->save();
    }

    /** Does the bearer token behind this request hold rw on a resource? */
    private function tokenAllows(Request $request, string $resource): bool
    {
        $token = $request->attributes->get('api_token');

        return $token instanceof ApiToken && $token->allows($resource, 'rw')
            && $token->user->consoleAllows($resource, 'rw');
    }

    /** Non-empty body the client prints verbatim; status for API-aware callers. */
    private function message(string $text, int $status): Response
    {
        return response($text, $status)->header('Content-Type', 'text/plain');
    }
}
