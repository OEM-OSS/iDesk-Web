<?php

namespace App\Http\Controllers\AdminApi;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Services\DeviceAddressBooks;
use App\Services\DeviceOwnership;
use App\Services\DuplicateDevices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DevicesController extends AdminApiController
{
    /**
     * GET /api/v1/devices — filters: id, name, user, group (owner's user
     * group), device_group, offline_days.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->token($request)->user;
        $devices = Device::visibleTo($actor)
            ->with(['user', 'group'])
            ->when($request->filled('id'), fn ($q) => $q
                ->where('rustdesk_id', 'like', '%'.$request->query('id').'%'))
            ->when($request->filled('name'), function ($q) use ($request) {
                $s = '%'.$request->query('name').'%';
                $q->where(fn ($q) => $q->where('alias', 'like', $s)
                    ->orWhere('hostname', 'like', $s));
            })
            ->when($request->filled('user'), function ($q) use ($request) {
                $s = '%'.$request->query('user').'%';
                $q->whereHas('user', fn ($u) => $u->where('username', 'like', $s)
                    ->orWhere('name', 'like', $s));
            })
            ->when($request->filled('group'), function ($q) use ($request) {
                $group = $request->query('group');
                $q->whereHas('user.groups', fn ($g) => is_numeric($group)
                    ? $g->where('user_groups.id', (int) $group)
                    : $g->where('user_groups.name', $group));
            })
            ->when($request->filled('device_group'), function ($q) use ($request) {
                $dg = $request->query('device_group');
                is_numeric($dg)
                    ? $q->where('device_group_id', (int) $dg)
                    : $q->whereHas('group', fn ($g) => $g->where('name', $dg));
            })
            ->when($request->filled('offline_days'), function ($q) use ($request) {
                $cutoff = now()->subDays((int) $request->query('offline_days'));
                $q->where(fn ($q) => $q->whereNull('last_online_at')
                    ->orWhere('last_online_at', '<', $cutoff));
            })
            ->orderBy('rustdesk_id')
            ->paginate($this->perPage($request));

        // One pass for the page, not one per device.
        $duplicates = DuplicateDevices::in(Device::visibleTo($actor));

        return $this->paginated($devices, fn (Device $d) => $this->serialize($d, $duplicates));
    }

    /** GET /api/v1/devices/{device}. */
    public function show(Device $device): JsonResponse
    {
        return $this->ok($this->serialize($device->load(['user', 'group'])));
    }

    /** POST /api/v1/devices/{device}/enable — clear disabled flag (soft-restore). */
    public function enable(Device $device): JsonResponse
    {
        if ($device->trashed()) {
            $device->restore();
        }

        ConsoleAudit::record('device.enable', 'Enabled device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);

        return $this->ok($this->serialize($device), 'Device enabled.');
    }

    /** POST /api/v1/devices/{device}/disable — soft-delete (revocable). */
    public function disable(Device $device): JsonResponse
    {
        $device->delete();

        ConsoleAudit::record('device.disable', 'Disabled device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);

        return $this->ok(null, 'Device disabled.');
    }

    /**
     * DELETE /api/v1/devices/{device}. Permanent. With
     * remove_from_address_books=true (needs address_book:rw on the token too)
     * the device's entries leave books writable by the operator (issue #85).
     * Off by default so existing callers see no change.
     */
    public function destroy(Request $request, Device $device): JsonResponse
    {
        $fromBooks = $request->boolean('remove_from_address_books');
        $token = $this->token($request);
        if ($fromBooks && (! $token->allows('address_book', 'rw') || ! $token->user->consoleAllows('address_book', 'rw'))) {
            return $this->fail("Token lacks 'rw' permission on 'address_book'.", 403, 403);
        }

        $id = $device->rustdesk_id;
        $device->forceDelete();

        ConsoleAudit::record('device.destroy', 'Destroyed device '.$id.' (API)', 'device', $id);

        if (! $fromBooks) {
            return $this->ok(null, 'Device deleted.');
        }

        $result = DeviceAddressBooks::remove([$id], $token->user, ' (API)');

        return $this->ok(['address_book_entries_removed' => $result['removed']], 'Device deleted.');
    }

    /**
     * POST /api/v1/devices/{device}/assign — set owner and/or device group.
     * Accepts user_id|user_name and device_group_id|device_group_name.
     */
    public function assign(Request $request, Device $device): JsonResponse
    {
        return $this->applyAssignment($request, $device);
    }

    /** POST /api/v1/devices/{device}/bind, /transfer or /unbind. */
    public function ownership(Request $request, Device $device, string $operation): JsonResponse
    {
        if (! $this->token($request)->user->is_admin) {
            return $this->fail('Only an administrator can change the owner.', 403);
        }
        if ($operation === 'unbind') {
            if ($request->filled('user_id') || $request->filled('user_name')) {
                return $this->fail('An unbind cannot specify a new owner.', 422);
            }
            $request->merge(['user_id' => null]);
        } elseif (! $request->filled('user_id') && ! $request->filled('user_name')) {
            return $this->fail('A new owner is required.', 422);
        }
        if ($request->hasAny(['device_group_id', 'device_group_name'])) {
            return $this->fail('Use assign to change a device group.', 422);
        }

        return $this->applyAssignment($request, $device, $operation);
    }

    private function applyAssignment(Request $request, Device $device, ?string $operation = null): JsonResponse
    {
        $actor = $this->token($request)->user;
        $request->validate([
            'user_id' => 'sometimes|nullable|integer|min:1',
            'user_name' => 'sometimes|nullable|string|max:255',
            'expected_user_id' => 'sometimes|nullable|integer|min:1',
            'device_group_id' => 'sometimes|nullable|integer|min:1',
            'device_group_name' => 'sometimes|nullable|string|max:255',
        ]);
        if ($request->filled('user_id') && $request->filled('user_name')) {
            return $this->fail('Use either a user ID or a user name.', 422);
        }
        $changes = [];

        if ($request->has('user_id') || $request->has('user_name')) {
            if ($request->filled('user_id')) {
                $user = User::find($request->input('user_id'));
            } elseif ($request->filled('user_name')) {
                $user = User::where('username', $request->input('user_name'))->first();
            } else {
                $user = null; // explicit unassign
            }

            if (($request->filled('user_id') || $request->filled('user_name')) && ! $user) {
                return $this->fail('User not found.', 404);
            }

            if ($user?->id !== $device->user_id && ! $this->token($request)->user->is_admin) {
                return $this->fail('Only an administrator can change the owner.', 403);
            }
            $changes['user_id'] = $user?->id;
        }

        if ($request->has('device_group_id') || $request->has('device_group_name')) {
            if ($request->filled('device_group_id')) {
                $group = DeviceGroup::find($request->input('device_group_id'));
            } elseif ($request->filled('device_group_name')) {
                $group = DeviceGroup::where('name', $request->input('device_group_name'))->first();
            } else {
                $group = null; // explicit unassign
            }

            if (($request->filled('device_group_id') || $request->filled('device_group_name')) && ! $group) {
                return $this->fail('Device group not found.', 404);
            }

            $actor = $this->token($request)->user;
            if ($group && $group->id !== $device->device_group_id && ! $actor->is_admin && ! in_array($group->id, $actor->accessibleDeviceGroupIds(), true)) {
                return $this->fail('Device group outside your scope.', 403);
            }
            $changes['device_group_id'] = $group?->id;
        }

        if ($changes === []) {
            return $this->fail('Nothing to assign; provide user_(id|name) or device_group_(id|name).', 422);
        }

        return DB::transaction(function () use ($actor, $device, $changes, $operation, $request) {
            $to = $changes['user_id'] ?? null;
            $eligible = $to === null || DeviceOwnership::eligible($to);
            $current = Device::query()->visibleTo($actor)->lockForUpdate()->findOrFail($device->id);
            $from = $current->user_id === null ? null : (int) $current->user_id;
            if (array_key_exists('user_id', $changes)) {
                $expected = $request->has('expected_user_id')
                    ? ($request->filled('expected_user_id') ? (int) $request->input('expected_user_id') : null)
                    : ($device->user_id === null ? null : (int) $device->user_id);
                if ($from !== $expected || ($operation !== null && DeviceOwnership::action($from, $to) !== 'device.'.$operation)) {
                    return $this->fail('The current owner no longer matches this operation.', 409);
                }
                if ($from !== $to && ! $actor->is_admin) {
                    return $this->fail('Only an administrator can change the owner.', 403);
                }
                if ($from !== $to && ! $eligible) {
                    return $this->fail('The new owner must be active.', 422);
                }
            }
            $current->fill($changes)->saveOrFail();
            DeviceOwnership::record($current, $from, $actor, 'API');
            if (array_key_exists('device_group_id', $changes)) {
                ConsoleAudit::record('device.assign', 'Reassigned device '.$current->rustdesk_id.' (API)',
                    'device', $current->rustdesk_id, $actor);
            }

            return $this->ok($this->serialize($current->fresh()->load(['user', 'group'])), 'Device assigned.');
        }, 3);
    }

    /**
     * possible_duplicates (issue #91) lists the RustDesk IDs this device looks
     * like among approved devices in the caller’s scope.
     */
    private function serialize(Device $device, ?DuplicateDevices $duplicates = null): array
    {
        $actor = $this->token(request())->user;
        $duplicates ??= DuplicateDevices::of($device, Device::visibleTo($actor));

        return [
            'id' => $device->id,
            'rustdesk_id' => $device->rustdesk_id,
            'uuid' => $device->uuid,
            'alias' => $device->alias,
            'hostname' => $device->hostname,
            'os' => $device->os,
            'platform' => $device->platform(),
            'cpu' => $device->cpu,
            'memory' => $device->memory,
            'version' => $device->version,
            'username' => $device->username,
            'note' => $device->note,
            'status' => $device->trashed() ? 'disabled' : ($device->isPending() ? 'pending' : 'active'),
            'online' => $device->isOnline(),
            'last_online_at' => $device->last_online_at?->toIso8601String(),
            'last_online_ip' => $device->last_online_ip,
            'registered_ip' => $device->registered_ip,
            'created_at' => $device->created_at?->toIso8601String(),
            'updated_at' => $device->updated_at?->toIso8601String(),
            'user' => $actor->is_admin && $device->user ? ['id' => $device->user->id, 'username' => $device->user->username] : null,
            'device_group' => $device->group ? ['id' => $device->group->id, 'name' => $device->group->name] : null,
            'disabled' => $device->trashed(),
            'possible_duplicates' => $device->trashed() ? [] : $duplicates->rustdeskIdsOf($device->id),
        ];
    }
}
