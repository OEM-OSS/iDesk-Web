<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\DeviceOwnership;
use App\Services\StaffHandover;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class UserList extends Component
{
    use AuthorizesConsole, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $role = 'all';

    #[Url(except: 'all')]
    public string $status = 'all';

    public int $perPage = 20;

    // Modal state — null means "create", otherwise id of user being edited.
    public bool $showModal = false;

    #[Locked]
    public ?int $editing = null;

    #[Locked]
    public string $editVersion = '';

    public string $username = '';

    public string $name = '';

    public string $email = '';

    /** @var array<int,int> user_group ids this user belongs to */
    public array $user_group_ids = [];

    public bool $is_admin = false;

    /**
     * Delegated role for the user being edited; null = standard user. Named
     * role_id on purpose — $role above is the list filter, not the editor.
     */
    public ?int $role_id = null;

    public bool $is_active = true;

    public string $password = '';

    /** @var array<int,int> device_group ids this user may access (non-admins) */
    public array $device_group_ids = [];

    // "Assign devices" modal — bulk-set the owner of several devices at once.
    public bool $showAssignModal = false;

    #[Locked]
    public ?int $assignUserId = null;

    public string $assignSearch = '';

    /** @var array<int,int> device ids selected in the assign modal */
    public array $assignDeviceIds = [];

    /** @var array<int,int> visible devices already owned when the modal opened */
    #[Locked]
    public array $assignInitialDeviceIds = [];

    /** The Users screen needs "View"; every mutator below re-checks "Manage". */
    #[Locked]
    public ?int $staffId = null;

    public ?int $successor_id = null;

    public bool $offboard = false;

    #[Locked]
    public ?array $staffResult = null;

    public function boot(): void
    {
        $this->authorizeConsole('user', 'r');
    }

    /**
     * Guard the target of a delegated user-manager's action (PLAN D4).
     *
     * A role-holder may only touch plain users: never themselves (self-edit is
     * the shortest path to granting yourself a device group or a better role —
     * My Account is where you edit yourself), never a super-admin, and never
     * another role-holder. A full administrator is unaffected.
     */
    private function guardTarget(User $target, ?User $actor = null): void
    {
        $actor ??= auth()->user();
        if ($actor->is_admin) {
            return;
        }

        abort_if($target->is($actor), 403);
        abort_if($target->is_admin || $target->role_id !== null, 403);
    }

    /**
     * Combine what a delegated actor is allowed to grant with what the target
     * already holds beyond the actor's reach.
     *
     * The out-of-reach rows were never rendered in the editor, so saving that
     * editor must not silently revoke them: an actor can only ever add or remove
     * within their own scope.
     *
     * @param  array<int,int>  $allowed  clamped ids the form submitted
     * @param  array<int,int>  $existing  ids the target already holds
     * @param  array<int,int>  $reachable  the subset of $existing the actor may manage
     * @return array<int,int>
     */
    private function mergeGrants(array $allowed, array $existing, array $reachable): array
    {
        return array_values(array_unique(array_merge($allowed, array_diff($existing, $reachable))));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRole(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'role', 'status');
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeConsole('user', 'rw');

        $this->resetForm();
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($id);
        $this->guardTarget($user);

        $this->resetForm();
        $this->editing = $user->id;
        $this->editVersion = $this->versionFor($user);
        $this->username = $user->username;
        $this->name = $user->name ?? '';
        $this->email = $user->email ?? '';
        $this->user_group_ids = $user->groups()->pluck('user_groups.id')->all();
        $this->is_admin = $user->is_admin;
        $this->role_id = $user->role_id;
        $this->is_active = $user->is_active;
        $this->device_group_ids = $user->deviceGroups()->pluck('device_groups.id')->all();
        $this->showModal = true;
    }

    private function versionFor(User $user): string
    {
        // Include memberships and field values: timestamps may only have second precision.
        $fields = $user->only(['updated_at', 'browser_session_version', 'is_active', 'is_admin',
            'role_id', 'username', 'name', 'email', 'oidc_status']);
        $fields['groups'] = $user->groups()->orderBy('user_groups.id')->pluck('user_groups.id');
        $fields['devices'] = $user->deviceGroups()->orderBy('device_groups.id')->pluck('device_groups.id');

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    public function save(): void
    {
        $this->authorizeConsole('user', 'rw');

        $validated = $this->validate([
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($this->editing), User::usernameFree($this->editing)],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editing), User::emailFree($this->editing)],
            'user_group_ids' => ['array'],
            'user_group_ids.*' => [Rule::exists('user_groups', 'id')],
            'is_admin' => ['boolean'],
            'role_id' => ['nullable', 'integer', Rule::exists('roles', 'id')],
            'is_active' => ['boolean'],
            'password' => [$this->editing ? 'nullable' : 'required', 'string', 'min:8'],
            'device_group_ids' => ['array'],
            'device_group_ids.*' => [Rule::exists('device_groups', 'id')],
        ]);

        DB::transaction(fn () => $this->saveLocked($validated), 3);
        $this->closeModal();
    }

    private function saveLocked(array $validated): void
    {
        $locked = User::lockForAdministration(auth()->user(), $this->editing ? [$this->editing] : []);
        $actor = $locked->get(auth()->id());
        $target = $locked->get($this->editing);
        if ($this->editing) {
            if (! $target || $this->editVersion !== $this->versionFor($target)) {
                throw ValidationException::withMessages(['username' => __('users.edit_conflict')]);
            }
            abort_if(! $actor->is_admin && ($target->is($actor) || $target->is_admin || $target->role_id !== null), 403);
            if (! $validated['is_admin'] || ! $validated['is_active']) {
                $target->ensureAdminRemains($locked);
            }
            abort_if($target->is($actor) && ! $validated['is_active'], 403);
        }

        $groupIds = array_map('intval', $validated['device_group_ids'] ?? []);
        $userGroupIds = array_map('intval', $validated['user_group_ids'] ?? []);
        unset($validated['device_group_ids'], $validated['user_group_ids']);

        // ---- Privilege-escalation guards for a delegated user-manager (D4) --
        // A role-holder with `user: rw` runs the same screen as a super-admin,
        // so everything that could hand out MORE authority than the actor holds
        // is stripped here. The blade hides these controls too, but that is
        // cosmetic — this block is the authority.
        if (! $actor?->is_admin) {
            // Never mint an administrator, and never assign or change a role:
            // roles are granted by super-admins only (see RoleList::mount).
            $validated['is_admin'] = false;
            unset($validated['role_id']);

            $existingDeviceGroupIds = [];
            $existingUserGroupIds = [];

            if ($this->editing) {
                $existingDeviceGroupIds = $target->deviceGroups()->pluck('device_groups.id')
                    ->map(fn ($id) => (int) $id)->all();
                $existingUserGroupIds = $target->userGroupIds();
            }

            // Device-group grants can only ever be handed out from what the
            // actor can see themselves — otherwise "manage users" would be a
            // back door onto the whole fleet via Device::scopeVisibleTo.
            $groupIds = $this->mergeGrants(
                $this->grantableDeviceGroupIds($groupIds, $actor),
                $existingDeviceGroupIds,
                $this->grantableDeviceGroupIds($existingDeviceGroupIds, $actor),
            );

            // …and the same clamp on user groups, which carry folder grants of
            // their own: clamping only the direct grants would leave "add them
            // to Finance staff" as a one-click way round the line above.
            $userGroupIds = $this->mergeGrants(
                $this->grantableUserGroupIds($userGroupIds, $actor),
                $existingUserGroupIds,
                $this->grantableUserGroupIds($existingUserGroupIds, $actor),
            );
        }

        // A super-admin needs no role: is_admin already outranks every matrix,
        // and leaving a stale role_id behind would make consoleAllows ambiguous
        // if the flag were later removed.
        if ($validated['is_admin']) {
            $validated['role_id'] = null;
        }

        $validated['name'] = $validated['name'] ?? null;
        $validated['email'] = ($validated['email'] ?? '') !== '' ? $validated['email'] : null;

        $previousRoleId = null;

        if ($this->editing) {
            // Blank password on edit = keep the current one.
            if (($validated['password'] ?? '') === '') {
                unset($validated['password']);
            }
            $user = $target;
            $previousRoleId = $user->role_id;
            $user->fill($validated);
            if ($user->isDirty('password') || ($user->isDirty('is_active') && ! $user->is_active)) {
                $user->revokeAllAccess();
            } else {
                if ($user->isDirty('email')) {
                    $user->discardUnusedPasswordResets();
                }
                if ($user->isDirty(['is_admin', 'role_id'])) {
                    $user->revokeBrowserSessions();
                } else {
                    $user->saveOrFail();
                }
            }
        } else {
            $user = User::create($validated);
        }

        // Admins see everything, so device-group grants only apply to non-admins.
        $user->deviceGroups()->sync($validated['is_admin'] ? [] : $groupIds);

        $user->groups()->sync($userGroupIds);

        // Surface a role grant in the audit trail — it is the single most
        // consequential thing this form can do.
        $roleNote = '';
        if ($previousRoleId !== $user->role_id) {
            $roleNote = ' (role: '.($user->role_id
                ? (string) Role::whereKey($user->role_id)->value('name')
                : 'standard user').')';
        }

        ConsoleAudit::record(
            $this->editing ? 'user.update' : 'user.create',
            ($this->editing ? 'Updated' : 'Created').' user '.$user->username.$roleNote,
            'user',
            $user->username,
        );
    }

    private static function activeVersion(User $user): string
    {
        // Revocation rotates the hidden session version even within the same second.
        return hash('sha256', json_encode($user->only([
            'id', 'is_active', 'browser_session_version', 'updated_at', 'is_admin', 'role_id', 'oidc_status',
        ]), JSON_THROW_ON_ERROR));
    }

    public function setActive(int $id, bool $active, ?string $expectedVersion = null): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // never lock yourself out
        }

        $this->resetValidation('activation');
        $user = DB::transaction(function () use ($id, $active, $expectedVersion): ?User {
            $locked = User::lockForAdministration(auth()->user(), [$id]);
            $target = $locked->get($id);
            abort_unless($target, 404);
            $this->guardTarget($target, $locked->get(auth()->id()));
            if ($target->is_active === $active) {
                return null;
            }
            if (! hash_equals(self::activeVersion($target), $expectedVersion ?? '')) {
                throw ValidationException::withMessages(['activation' => __('users.edit_conflict')]);
            }
            if (! $active) {
                $target->ensureAdminRemains($locked);
                $target->is_active = false;
                $target->revokeAllAccess();
            } else {
                $target->update(['is_active' => true]);
            }

            return $target;
        }, 3);

        if ($user === null) {
            return;
        }
        ConsoleAudit::record(
            $user->is_active ? 'user.enable' : 'user.disable',
            ($user->is_active ? 'Enabled' : 'Disabled').' user '.$user->username,
            'user',
            $user->username,
        );
    }

    /**
     * Let in an account that SSO created pending approval (#123). Until this
     * runs, every sign-in it makes is turned away.
     */
    public function approveSso(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        DB::transaction(function () use ($id) {
            // Assignment may target this same account during approval.
            $users = $this->lockConsoleUsers('user', [$id]);
            $actor = $users->get(auth()->id());
            $user = $users->get($id);
            abort_unless($user, 404);
            $this->guardTarget($user, $actor);
            if (! $user->isSsoPending()) {
                return;
            }
            // Approval activates every pre-provisioned grant, including
            // shared books and indirect device-group access.
            if (! $actor->is_admin) {
                $groups = $user->userGroupIds();
                abort_if(array_diff($groups, UserGroup::grantableIds($actor, $groups)) !== []
                    || array_diff($user->accessibleDeviceGroupIds(), $actor->accessibleDeviceGroupIds()) !== [], 403);
                $this->checkDirectSsoGrants($actor, $user);
            }

            $user->forceFill(['oidc_status' => 'active'])->saveOrFail();
            ConsoleAudit::record('user.approve', 'Approved SSO user '.$user->username, 'user', $user->username, $actor);
        }, 3);
    }

    /** Check the pending user's own grants, including rows outside the approver's scope. */
    private function checkDirectSsoGrants(User $actor, User $user): void
    {
        // Discover candidates without taking rule locks ahead of the books.
        $grants = AddressBookRule::where('subject_type', 'user')->where('subject_id', $user->id);
        $directIds = (clone $grants)->pluck('address_book_id')->all();
        $bookIds = AddressBook::where('is_personal', false)
            ->where(fn ($q) => $q->whereIntegerInRaw('id', $directIds)
                ->orWhere('owner_user_id', $user->id))
            ->pluck('id')->all();
        $books = AddressBook::whereKey($bookIds)->where('is_personal', false)
            ->orderBy('id')->lockForUpdate()->get(['id', 'owner_user_id', 'is_personal']);
        $direct = $grants->orderBy('id')->lockForUpdate()->get()->groupBy('address_book_id');
        // A new grant on an undiscovered book requires a fresh approval.
        abort_if(array_diff($direct->keys()->all(), $directIds, $bookIds) !== [], 403);
        if ($books->isNotEmpty()) {
            abort_unless($actor->consoleAllows('address_book', 'rw'), 403);
            $books->load(['rules' => fn ($rules) => $rules->orderBy('id')->lockForUpdate()]);
            $actorGroups = $actor->userGroupIds();
            foreach ($books as $book) {
                abort_if((int) $book->owner_user_id === $user->id, 403);
                $rights = $book->rightsFor($actor, $actorGroups);
                foreach ($direct->get($book->id, []) as $rule) {
                    abort_unless($rule->within($rights), 403);
                }
            }
        }

        $owned = Device::withTrashed()->where('user_id', $user->id)->orderBy('id')->lockForUpdate();
        $ids = (clone $owned)->pluck('id')->all();
        if ($ids !== []) {
            abort_unless($actor->consoleAllows('device', 'rw')
                && $owned->visibleWithTrashed($actor)->pluck('id')->all() === $ids, 403);
        }
    }

    /**
     * Admin "Reset 2FA" (PLAN B6): wipe the user's TOTP secret, flags, replay
     * pointer and recovery codes so they must re-enroll. Break-glass for a
     * locked-out operator; audited.
     */
    public function resetTwoFactor(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($id);
        $this->guardTarget($user);

        if (! $user->hasTwoFactorEnabled() && $user->recoveryCodes()->doesntExist() && $user->totp_secret === null) {
            return; // nothing to reset
        }

        $user->clearTwoFactor();

        ConsoleAudit::record('user.2fa-reset', 'Reset two-factor authentication for '.$user->username, 'user', $user->username);
    }

    /** Kick a user everywhere: RustDesk clients, console sessions, remember-me. */
    public function forceLogout(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // use the account menu to log yourself out
        }

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        $user->revokeAllAccess();

        ConsoleAudit::record('user.force-logout', 'Forced logout of '.$user->username, 'user', $user->username);
    }

    public function openHandover(int $id): void
    {
        abort_unless(auth()->user()?->is_admin && $id !== auth()->id(), 403);
        $this->closeHandover();
        $this->staffResult = null;
        $this->staffId = User::findOrFail($id)->id;
    }

    public function closeHandover(): void
    {
        $this->reset('staffId', 'successor_id', 'offboard');
        $this->resetValidation();
    }

    public function applyHandover(): void
    {
        abort_unless(auth()->user()?->is_admin && $this->staffId !== null, 403);
        $this->staffResult = StaffHandover::run(auth()->user(), $this->staffId, $this->successor_id, $this->offboard);
        $this->closeHandover();
    }

    public function deleteUser(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // cannot delete yourself
        }

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        DeviceOwnership::deleteUser($user, auth()->user(), 'console');
    }

    // --- Assign devices (bulk owner reassignment) ----------------------------

    public function openAssign(int $userId): void
    {
        $this->authorizeConsole('user', 'rw');
        $this->authorizeConsole('device', 'rw');
        $this->guardTarget(User::findOrFail($userId));

        $this->assignUserId = $userId;
        $this->assignSearch = '';
        // Preselect the devices this user already owns — but only the ones the
        // actor can see, so the checkbox state matches what saveAssign will act
        // on and a device out of scope is never silently released.
        $this->assignInitialDeviceIds = $this->assignableDevices(auth()->user())
            ->where('user_id', $userId)->pluck('id')->all();
        $this->assignDeviceIds = $this->assignInitialDeviceIds;
        $this->showAssignModal = true;
    }

    /**
     * The devices this actor may re-own (PLAN D4).
     *
     * Ownership is row scope, and row scope never comes from a role: an actor
     * hands out only devices they can already see themselves. Without this the
     * modal both listed the whole fleet and re-owned any id posted to it, which
     * is a complete bypass of device-group access — reassign a hidden device to
     * an account you control, sign in as it, and the device is yours.
     */
    private function assignableDevices(User $actor)
    {
        if ($actor->is_admin) {
            return Device::query();
        }
        abort_unless($actor->consoleAllows('device', 'rw'), 403);

        return Device::query()->visibleTo($actor)->whereDoesntHave('user',
            fn ($owner) => $owner->where('is_admin', true)->orWhereNotNull('role_id'));
    }

    public function saveAssign(): void
    {
        $this->authorizeConsole('user', 'rw');
        $this->authorizeConsole('device', 'rw');
        abort_if($this->assignUserId === null, 404);

        $initial = array_fill_keys($this->assignInitialDeviceIds, true);
        $wanted = array_fill_keys(array_map('intval', $this->assignDeviceIds), true);
        $bind = array_diff_key($wanted, $initial);
        $release = array_diff_key($initial, $wanted);
        $changedIds = array_keys($bind + $release);

        // Discover candidate owners only. Both scope and ownership are checked again under lock.
        $sessionUser = auth()->user();
        $ownerIds = $sessionUser->is_admin || ! $changedIds ? [] : $this->assignableDevices($sessionUser)
            ->whereIntegerInRaw('id', $changedIds)->whereNotNull('user_id')->distinct()->pluck('user_id')->all();

        DB::transaction(function () use ($bind, $changedIds, $ownerIds) {
            $users = $this->lockConsoleUsers('user', [$this->assignUserId, ...$ownerIds]);
            $actor = $users->get(auth()->id());
            abort_unless($actor->consoleAllows('device', 'rw'), 403);
            $user = $users->get($this->assignUserId);
            abort_unless($user, 404);
            $this->guardTarget($user, $actor);
            abort_unless($user->is_active && ! $user->isSsoPending(), 422);
            $assigned = $released = 0;
            // Unchanged boxes say nothing about a concurrent administrator's edits.
            // Reapply the current scope to both sides of the explicit change.
            $this->assignableDevices($actor)
                ->whereIntegerInRaw('id', $changedIds)
                ->lockForUpdate()->chunkById(100, function ($devices) use ($actor, $bind, $user, $users, &$assigned, &$released) {
                    foreach ($devices as $device) {
                        if (! $actor->is_admin && $device->user_id !== null) {
                            // Skip a new, unlocked owner instead of taking a user lock after a device lock.
                            $owner = $users->get($device->user_id);
                            if (! $owner || $owner->is_admin || $owner->role_id !== null) {
                                continue;
                            }
                        }
                        $stillOwned = (int) $device->user_id === $user->id;
                        if (isset($bind[$device->id])) {
                            if (! $stillOwned) {
                                DeviceOwnership::setLocked($device, $user->id, $actor, 'scoped bulk assignment');
                                $assigned++;
                            }
                        } elseif ($stillOwned) {
                            DeviceOwnership::setLocked($device, null, $actor, 'scoped bulk assignment');
                            $released++;
                        }
                    }
                });
            ConsoleAudit::record('user.assign-devices',
                "Assigned {$assigned} device(s) to {$user->username}, released {$released} device(s)",
                'user', $user->username, $actor);
        }, 3);

        $this->closeAssign();
    }

    public function closeAssign(): void
    {
        $this->showAssignModal = false;
        $this->reset('assignUserId', 'assignDeviceIds', 'assignInitialDeviceIds', 'assignSearch');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset('editing', 'editVersion', 'username', 'name', 'email', 'user_group_ids', 'is_admin', 'role_id', 'is_active', 'password', 'device_group_ids');
        $this->resetValidation();
    }

    public function render()
    {
        $users = User::query()
            ->with(['groups', 'role'])
            ->withCount('devices')
            ->when($this->search !== '', function ($q) {
                $s = '%'.$this->search.'%';
                $q->where(function ($q) use ($s) {
                    $q->where('username', 'like', $s)
                        ->orWhere('name', 'like', $s)
                        ->orWhere('email', 'like', $s);
                });
            })
            ->when($this->role === 'admin', fn ($q) => $q->where('is_admin', true))
            ->when($this->role === 'user', fn ($q) => $q->where('is_admin', false))
            ->when($this->status === 'active', fn ($q) => $q->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('oidc_status')->orWhere('oidc_status', '!=', 'pending')))
            ->when($this->status === 'pending', fn ($q) => $q->where('oidc_status', 'pending'))
            ->when($this->status === 'disabled', fn ($q) => $q->where('is_active', false))
            ->orderBy('username')
            ->paginate($this->perPage);

        // Candidate devices for the assign modal (filtered by its own search).
        $assignDevices = collect();
        if ($this->showAssignModal) {
            $assignDevices = $this->assignableDevices(auth()->user())
                ->when($this->assignSearch !== '', function ($q) {
                    $s = '%'.$this->assignSearch.'%';
                    $q->where(fn ($q) => $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('alias', 'like', $s)
                        ->orWhere('hostname', 'like', $s));
                })
                ->orderBy('rustdesk_id')
                ->limit(200)
                ->get(['id', 'rustdesk_id', 'alias', 'hostname', 'user_id']);
        }

        $admin = (bool) auth()->user()?->is_admin;
        $staff = $admin && $this->staffId ? User::find($this->staffId) : null;
        $rotate = $admin ? ($this->staffResult['rotate_book_ids'] ?? []) : [];

        return view('livewire.user-list', [
            'staff' => $staff,
            'successors' => $staff ? User::query()->where('id', '!=', $staff->id)->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('oidc_status')->orWhere('oidc_status', '!=', 'pending'))
                ->orderBy('username')->get(['id', 'username']) : collect(),
            'rotateBooks' => $rotate ? AddressBook::whereIntegerInRaw('id', $rotate)->orderBy('name')->get(['id', 'name']) : collect(),
            'users' => $users,
            'activeVersions' => $users->getCollection()->mapWithKeys(
                fn (User $user) => [$user->id => self::activeVersion($user)],
            )->all(),
            'roles' => Role::orderBy('name')->get(),
            // The pickers offer only what save() would actually accept from this
            // actor, so a delegated user-manager is never shown a grant that
            // would be silently dropped (or a folder name they cannot see).
            'userGroups' => $this->grantableUserGroups(),
            'deviceGroups' => $this->grantableDeviceGroups(),
            'assignDevices' => $assignDevices,
        ]);
    }
}
