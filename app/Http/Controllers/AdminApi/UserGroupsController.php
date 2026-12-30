<?php

namespace App\Http\Controllers\AdminApi;

use App\Models\ConsoleAudit;
use App\Models\GroupAccess;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserGroupsController extends AdminApiController
{
    /** GET /api/v1/user-groups. */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->token($request)->user;
        $groups = UserGroup::query()
            ->when(! $actor->is_admin, fn ($q) => $q->whereIn('id', $actor->visibleUserGroupIds()))
            ->withCount('users')
            ->when($request->filled('name'), fn ($q) => $q
                ->where('name', 'like', '%'.$request->query('name').'%'))
            ->orderBy('name')
            ->paginate($this->perPage($request));

        return $this->paginated($groups, fn (UserGroup $g) => $this->serialize($g));
    }

    /** GET /api/v1/user-groups/{userGroup} — includes membership. */
    public function show(Request $request, UserGroup $userGroup): JsonResponse
    {
        return $this->ok($this->serialize($userGroup->loadCount('users'), $this->canListMembers($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('user_groups', 'name')],
            'note' => ['nullable', 'string'],
        ]);

        $actor = $this->token($request)->user;
        $group = DB::transaction(function () use ($data, $actor) {
            $group = UserGroup::create($data);
            if (! $actor->is_admin) {
                $group->users()->attach($actor->id);
            }

            return $group;
        });

        ConsoleAudit::record('group.create', 'Created user group '.$group->name.' (API)', 'group', $group->name);

        return $this->created($this->serialize($group->loadCount('users')), 'User group created.');
    }

    public function update(Request $request, UserGroup $userGroup): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('user_groups', 'name')->ignore($userGroup->id)],
            'note' => ['nullable', 'string'],
        ]);

        $userGroup->update($data);

        ConsoleAudit::record('group.update', 'Updated user group '.$userGroup->name.' (API)', 'group', $userGroup->name);

        return $this->ok($this->serialize($userGroup->loadCount('users')), 'User group updated.');
    }

    public function destroy(UserGroup $userGroup): JsonResponse
    {
        $name = $userGroup->name;
        DB::transaction(function () use ($userGroup) {
            GroupAccess::purgeFor(GroupAccess::ACCESSOR_USER_GROUP, $userGroup->id);
            $userGroup->users()->detach();
            $userGroup->delete();
        });

        ConsoleAudit::record('group.delete', 'Deleted user group '.$name.' (API)', 'group', $name);

        return $this->ok(null, 'User group deleted.');
    }

    /** POST /api/v1/user-groups/{userGroup}/members — add by user_id or user_name. */
    public function addMember(Request $request, UserGroup $userGroup): JsonResponse
    {
        $user = $this->resolveUser($request);
        if (! $user) {
            return $this->fail('User not found.', 404);
        }

        $userGroup->users()->syncWithoutDetaching([$user->id]);

        ConsoleAudit::record('group.update', 'Added '.$user->username.' to user group '.$userGroup->name.' (API)', 'group', $userGroup->name);

        return $this->ok($this->serialize($userGroup->loadCount('users'), $this->canListMembers($request)), 'Member added.');
    }

    /** DELETE /api/v1/user-groups/{userGroup}/members — remove by user_id or user_name. */
    public function removeMember(Request $request, UserGroup $userGroup): JsonResponse
    {
        $user = $this->resolveUser($request);
        if (! $user) {
            return $this->fail('User not found.', 404);
        }

        $userGroup->users()->detach($user->id);

        ConsoleAudit::record('group.update', 'Removed '.$user->username.' from user group '.$userGroup->name.' (API)', 'group', $userGroup->name);

        return $this->ok(null, 'Member removed.');
    }

    private function canListMembers(Request $request): bool
    {
        $token = $this->token($request);

        return $token->allows('user', 'r') && $token->user->consoleAllows('user', 'r');
    }

    private function resolveUser(Request $request): ?User
    {
        $token = $this->token($request);
        abort_unless($token->allows('user', 'rw') && $token->user->consoleAllows('user', 'rw'), 403);
        $users = User::query();
        if (! $token->user->is_admin) {
            $users->where('is_admin', false)->whereNull('role_id');
        }
        if ($request->filled('user_id')) {
            return $users->find($request->input('user_id'));
        }
        if ($request->filled('user_name')) {
            return $users->where('username', $request->input('user_name'))->first();
        }

        return null;
    }

    private function serialize(UserGroup $group, bool $withMembers = false): array
    {
        $out = [
            'id' => $group->id,
            'name' => $group->name,
            'note' => $group->note,
            'users_count' => $group->users_count ?? $group->users()->count(),
        ];

        if ($withMembers) {
            $out['members'] = $group->users()->orderBy('username')
                ->get(['users.id', 'username'])
                ->map(fn ($u) => ['id' => $u->id, 'username' => $u->username])->all();
        }

        return $out;
    }
}
