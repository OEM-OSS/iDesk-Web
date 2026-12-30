<?php

namespace App\Livewire\Concerns;

use App\Models\DeviceGroup;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Collection;

/**
 * Console permission checks for Livewire components (PLAN D4).
 *
 * Route middleware only gates the initial page load; /livewire/update is
 * reachable directly, and a single screen commonly mixes read and write, so the
 * component is the authoritative surface. Boot checks the read level on every request, each
 * mutator re-checks the write level.
 */
trait AuthorizesConsole
{
    protected function authorizeConsole(string $resource, string $level = 'r'): void
    {
        $actor = auth()->user();
        abort_unless($actor?->is_active && $actor->consoleAllows($resource, $level), 403);
    }

    /** Inside the issuance transaction, serialize with logout, password changes and offboarding. */
    protected function lockConsoleIssuer(string $resource): User
    {
        return $this->lockConsoleUsers($resource, [])->get(auth()->id());
    }

    /**
     * Lock the issuer together with any affected users in a single primary-key order.
     *
     * @param  array<int,int>  $ids
     * @return Collection<int,User>
     */
    protected function lockConsoleUsers(string $resource, array $ids): Collection
    {
        $sessionUser = auth()->user();
        abort_unless($sessionUser, 403);
        $users = User::query()->whereIntegerInRaw('id', [$sessionUser->id, ...$ids])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $users->get($sessionUser->id);
        if (request()->hasSession()) {
            $version = request()->session()->get(User::BROWSER_SESSION);
            abort_unless(is_string($version) && $version !== '', 403);
        } else {
            // Livewire's component tests can dispatch without the session middleware.
            abort_unless(app()->runningUnitTests(), 403);
            $version = $sessionUser->browser_session_version;
        }

        abort_unless($actor?->is_active && ! $actor->isSsoPending()
            && $actor->browser_session_version === $version
            && $actor->browser_session_version === $sessionUser->browser_session_version
            && $actor->consoleAllows($resource, 'rw'), 403);

        return $users;
    }

    /** Convenience for views/components that need the answer without aborting. */
    protected function consoleAllows(string $resource, string $level = 'r'): bool
    {
        return (bool) auth()->user()?->consoleAllows($resource, $level);
    }

    /**
     * Drop any device group the actor cannot see themselves (PLAN D4).
     *
     * Row visibility never comes from a role, so "manage users" or "manage
     * groups" must not become a way to hand out — to a puppet account, to a
     * group the actor belongs to, or to anyone else — access the actor does not
     * already hold. A super-admin is unclamped.
     *
     * @param  array<int,mixed>  $ids
     * @return array<int,int>
     */
    protected function grantableDeviceGroupIds(array $ids, ?User $actor = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $actor ??= auth()->user();
        if ($actor?->is_admin) {
            return $ids;
        }

        return array_values(array_intersect($ids, $actor?->accessibleDeviceGroupIds() ?? []));
    }

    /**
     * Apply the same membership checks as the admin API and invitation redemption.
     *
     * @param  array<int,mixed>  $ids
     * @return array<int,int>
     */
    protected function grantableUserGroupIds(array $ids, ?User $actor = null): array
    {
        $actor ??= auth()->user();

        return $actor ? UserGroup::grantableIds($actor, $ids) : [];
    }

    /**
     * Device groups to offer in a grant picker: everything for a super-admin,
     * otherwise only what this actor could actually hand out.
     *
     * @return Collection<int,DeviceGroup>
     */
    protected function grantableDeviceGroups()
    {
        $actor = auth()->user();

        return DeviceGroup::orderBy('name')
            ->when(! $actor?->is_admin, fn ($q) => $q->whereIn('id', $actor?->accessibleDeviceGroupIds() ?: [0]))
            ->get();
    }

    /**
     * User groups to offer in a grant picker, clamped the same way.
     *
     * @return Collection<int,UserGroup>
     */
    protected function grantableUserGroups()
    {
        $groups = UserGroup::orderBy('name')->get();

        if (auth()->user()?->is_admin) {
            return $groups;
        }

        $grantable = $this->grantableUserGroupIds($groups->pluck('id')->all());

        return $groups->whereIn('id', $grantable)->values();
    }
}
