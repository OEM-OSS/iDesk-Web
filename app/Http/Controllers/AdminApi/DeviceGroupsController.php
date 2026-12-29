<?php

namespace App\Http\Controllers\AdminApi;

use App\Models\ApiToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\GroupAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeviceGroupsController extends AdminApiController
{
    /** GET /api/v1/device-groups. */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->token($request)->user;
        $groups = DeviceGroup::query()
            ->when(! $actor->is_admin, fn ($q) => $q->whereIn('id', $actor->accessibleDeviceGroupIds()))
            ->withCount(['devices' => fn ($query) => $query->approved()])
            ->when($request->filled('name'), fn ($q) => $q
                ->where('name', 'like', '%'.$request->query('name').'%'))
            ->orderBy('name')
            ->paginate($this->perPage($request));

        return $this->paginated($groups, fn (DeviceGroup $g) => $this->serialize($g));
    }

    public function show(Request $request, DeviceGroup $deviceGroup): JsonResponse
    {
        return $this->ok($this->serialize($deviceGroup, $this->token($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('device_groups', 'name')],
            'note' => ['nullable', 'string'],
        ]);

        $actor = $this->token($request)->user;
        $group = DB::transaction(function () use ($actor, $data) {
            $group = DeviceGroup::create($data);
            // A delegated creator can manage this new, empty folder only.
            if (! $actor->is_admin) {
                $actor->deviceGroups()->attach($group->id);
            }

            return $group;
        });

        ConsoleAudit::record('group.create', 'Created device group '.$group->name.' (API)', 'group', $group->name);

        return $this->created($this->serialize($group), 'Device group created.');
    }

    public function update(Request $request, DeviceGroup $deviceGroup): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('device_groups', 'name')->ignore($deviceGroup->id)],
            'note' => ['nullable', 'string'],
        ]);

        $deviceGroup->update($data);

        ConsoleAudit::record('group.update', 'Updated device group '.$deviceGroup->name.' (API)', 'group', $deviceGroup->name);

        return $this->ok($this->serialize($deviceGroup), 'Device group updated.');
    }

    public function destroy(DeviceGroup $deviceGroup): JsonResponse
    {
        $name = $deviceGroup->name;
        // Detach devices (keep them), then remove the folder.
        DB::transaction(function () use ($deviceGroup) {
            GroupAccess::purgeFor(GroupAccess::TARGET_DEVICE_GROUP, $deviceGroup->id);
            $deviceGroup->devices()->update(['device_group_id' => null]);
            $deviceGroup->userGroups()->detach();
            $deviceGroup->delete();
        });

        ConsoleAudit::record('group.delete', 'Deleted device group '.$name.' (API)', 'group', $name);

        return $this->ok(null, 'Device group deleted.');
    }

    /** POST /api/v1/device-groups/{deviceGroup}/members — put a device in this folder. */
    public function addMember(Request $request, DeviceGroup $deviceGroup): JsonResponse
    {
        $device = $this->resolveDevice($request);
        if (! $device) {
            return $this->fail('Device not found.', 404);
        }

        $device->update(['device_group_id' => $deviceGroup->id]);

        ConsoleAudit::record('group.update', 'Added device '.$device->rustdesk_id.' to '.$deviceGroup->name.' (API)', 'group', $deviceGroup->name);

        return $this->ok($this->serialize($deviceGroup, $this->token($request)), 'Device added.');
    }

    /** DELETE /api/v1/device-groups/{deviceGroup}/members — remove a device from this folder. */
    public function removeMember(Request $request, DeviceGroup $deviceGroup): JsonResponse
    {
        $device = $this->resolveDevice($request);
        if (! $device) {
            return $this->fail('Device not found.', 404);
        }

        if ($device->device_group_id === $deviceGroup->id) {
            $device->update(['device_group_id' => null]);
        }

        ConsoleAudit::record('group.update', 'Removed device '.$device->rustdesk_id.' from '.$deviceGroup->name.' (API)', 'group', $deviceGroup->name);

        return $this->ok(null, 'Device removed.');
    }

    private function resolveDevice(Request $request): ?Device
    {
        $token = $this->token($request);
        abort_unless($token->allows('device', 'rw') && $token->user->consoleAllows('device', 'rw'), 403);
        $visible = Device::visibleTo($token->user);
        if ($request->filled('device_id')) {
            return $visible->find($request->input('device_id'));
        }
        if ($request->filled('rustdesk_id')) {
            return $visible->where('rustdesk_id', $request->input('rustdesk_id'))->first();
        }

        return null;
    }

    private function serialize(DeviceGroup $group, ?ApiToken $token = null): array
    {
        $out = [
            'id' => $group->id,
            'name' => $group->name,
            'note' => $group->note,
        ];

        if ($token?->allows('device', 'r') && $token->user->consoleAllows('device', 'r')) {
            $out['devices'] = $group->devices()->visibleTo($token->user)->approved()->orderBy('rustdesk_id')
                ->get(['id', 'rustdesk_id', 'alias', 'hostname'])
                ->map(fn ($d) => [
                    'id' => $d->id,
                    'rustdesk_id' => $d->rustdesk_id,
                    'alias' => $d->alias,
                    'hostname' => $d->hostname,
                ])->all();
            $out['devices_count'] = count($out['devices']);
        } else {
            $out['devices_count'] = $group->devices_count ?? $group->devices()->approved()->count();
        }

        return $out;
    }
}
