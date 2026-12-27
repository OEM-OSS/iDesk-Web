<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'note'])]
class UserGroup extends Model
{
    protected static function booted(): void
    {
        static::deleted(fn (self $group) => AddressBookRule::where('subject_type', 'group')
            ->where('subject_id', $group->id)->delete());
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_group_user');
    }

    /** Device groups (folders) every member of this user group may see. */
    public function deviceGroups(): BelongsToMany
    {
        return $this->belongsToMany(DeviceGroup::class, 'device_group_user_group');
    }

    /**
     * Device-group ids that membership of THIS group hands out: the folder
     * picker (device_group_user_group) plus every "accessed from" grant naming
     * this group as the accessor (group_accesses).
     *
     * This is the same union User::accessibleDeviceGroupIds() computes from the
     * member's side, asked from the group's side instead — which is what a
     * caller needs to answer "would putting someone in this group let them see
     * more than I can?" (PLAN D4 escalation clamp).
     *
     * @return array<int,int>
     */
    public function grantedDeviceGroupIds(): array
    {
        $direct = $this->deviceGroups()->pluck('device_groups.id');

        $viaAccess = GroupAccess::query()
            ->where('target_type', GroupAccess::TARGET_DEVICE_GROUP)
            ->where('accessor_type', GroupAccess::ACCESSOR_USER_GROUP)
            ->where('accessor_id', $this->id)
            ->pluck('target_id');

        return $direct->merge($viaAccess)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Membership delegates both folder visibility and shared book access.
     * Changing who benefits from a book rule requires the same authority
     * as editing the rule, even if that rule only grants read access.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    public static function grantableIds(User $actor, array $ids, ?ApiToken $token = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || ($actor->is_admin && ($token === null || $token->allows('address_book', 'rw')))) {
            return $ids;
        }

        if (! $actor->is_admin) {
            $folders = $actor->accessibleDeviceGroupIds();
            $ids = self::whereIn('id', $ids)->get()
                ->filter(fn (self $group) => array_diff($group->grantedDeviceGroupIds(), $folders) === [])
                ->values()->modelKeys();
        }
        if ($ids === []) {
            return [];
        }

        // Check all affected books, including those invisible to this actor.
        // Load every rule so permissionFor() sees the actor's own grants too.
        $books = AddressBook::where('is_personal', false)
            ->whereHas('rules', fn ($q) => $q->where('subject_type', 'group')->whereIn('subject_id', $ids))
            ->with('rules')
            ->get(['id', 'owner_user_id', 'is_personal']);
        if ($books->isEmpty()) {
            return $ids;
        }

        $canManage = $actor->consoleAllows('address_book', 'rw')
            && ($token === null || $token->allows('address_book', 'rw'));
        $memberships = $canManage ? $actor->userGroupIds() : [];
        foreach ($books as $book) {
            $rights = $book->rightsFor($actor, $memberships);
            foreach ($book->rules->where('subject_type', 'group') as $grant) {
                if (! $canManage || ! $grant->within($rights)) {
                    $ids = array_diff($ids, [$grant->subject_id]);
                }
            }
        }

        return array_values($ids);
    }

    /**
     * User-group ids "accessed from" this group (PLAN B4): user groups whose
     * members may see THIS group's members. Stored as group_accesses rows with
     * accessor = each of those groups, target = this group.
     *
     * @return array<int,int>
     */
    public function accessorUserGroupIds(): array
    {
        return GroupAccess::query()
            ->where('target_type', GroupAccess::TARGET_USER_GROUP)
            ->where('target_id', $this->id)
            ->where('accessor_type', GroupAccess::ACCESSOR_USER_GROUP)
            ->pluck('accessor_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Replace the set of user groups that may access this group's members. */
    public function syncAccessorUserGroups(array $userGroupIds): void
    {
        GroupAccess::syncAccessors(
            GroupAccess::TARGET_USER_GROUP,
            $this->id,
            array_map('intval', $userGroupIds),
        );
    }
}
