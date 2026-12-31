<?php

namespace App\Models;

use App\Support\ConsoleLocale;
use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Fillable(['username', 'name', 'email', 'password', 'avatar', 'is_admin', 'role_id', 'is_active', 'note', 'devices_columns', 'devices_sort', 'devices_sort_direction', 'theme', 'locale', 'setup_wizard_dismissed_at', 'setup_wizard_completed_at'])]
#[Hidden(['password', 'remember_token', 'totp_secret', 'browser_session_version', 'account_uid'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const BROWSER_SESSION = 'browser_session_version';

    public const DEFAULT_PASSWORD = 'changeme';

    // Mirror the DB default so a freshly constructed (unsaved/unrefreshed)
    // model doesn't read as disabled (null) — EnsureUserIsActive depends on it.
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    /** Console themes a user can pick (issue #94). "system" follows the browser. */
    public const THEMES = ['dark', 'light', 'system'];

    /** Console languages, by code, with the name each is shown under (always its own). */
    public const LOCALES = ConsoleLocale::NAMES;

    /** The saved theme, or dark when none is saved. */
    public function themePreference(): string
    {
        return in_array($this->theme, self::THEMES, true) ? $this->theme : 'dark';
    }

    public function needsNewPassword(): bool
    {
        return $this->must_change_password && config('idesk.force_password_change');
    }

    /** Called only after verifying the supplied password. */
    public function flagDefaultPassword(string $plain): void
    {
        if ($plain !== self::DEFAULT_PASSWORD || $this->must_change_password) {
            return;
        }

        // A concurrent password change must not put the new credentials back on hold.
        static::whereKey($this->id)
            ->where('password', $this->getRawOriginal('password'))
            ->where('browser_session_version', $this->browser_session_version)
            ->update(['must_change_password' => true]);
        $this->must_change_password = true;
        $this->syncOriginalAttribute('must_change_password');
    }

    /**
     * The account a typed username signs in to: the exact name, else the one
     * account whose name differs only in letter case. MySQL and MariaDB compare
     * names without case and SQLite does not, so "Admin" signed in on one
     * install and not on another (#222).
     */
    public static function forLogin(string $username): ?self
    {
        if ($username === '') {
            return null;
        }

        $exact = static::where('username', $username)->first();
        if ($exact) {
            return $exact;
        }

        // Two accounts that differ only in case can exist on an older SQLite
        // install. A name that fits both signs in to neither.
        $matches = static::whereRaw('lower(username) = lower(?)', [$username])->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** Whether an account has this username, ignoring letter case. */
    public static function usernameTaken(string $username, ?int $except = null): bool
    {
        return static::whereRaw('lower(username) = lower(?)', [$username])
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->exists();
    }

    /**
     * Validation rule: no account has this username in any letter case. The
     * unique rule alone is case-sensitive on SQLite.
     */
    public static function usernameFree(?int $except = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($except) {
            if (is_string($value) && static::usernameTaken($value, $except)) {
                $fail('validation.unique')->translate();
            }
        };
    }

    /** Email is also a first-time SSO and password recovery identifier. */
    public static function emailTaken(string $email, ?int $except = null): bool
    {
        return static::whereRaw('LOWER(email) = LOWER(?)', [$email])
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->exists();
    }

    public static function emailFree(?int $except = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($except) {
            if (is_string($value) && static::emailTaken($value, $except)) {
                $fail('validation.unique')->translate();
            }
        };
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            // App-key AES encryption at rest for the TOTP secret (PLAN B6).
            'totp_secret' => 'encrypted',
            'totp_enabled' => 'boolean',
            'totp_confirmed_at' => 'datetime',
            // Devices-screen column selection (issue #16); null = defaults.
            'devices_columns' => 'array',
            // First-run guide: either stamp means stop offering it.
            'setup_wizard_dismissed_at' => 'datetime',
            'setup_wizard_completed_at' => 'datetime',
        ];
    }

    /**
     * A deleted user takes any strategy assigned to it with it (the pivot row
     * cascades), so every device that resolved through this user must be
     * re-resolved. The console detaches the devices with a query-builder update
     * before deleting, which fires no model events — hence the full recompute
     * rather than a targeted one.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->must_change_password && $user->isDirty('password') && ! $user->isDirty('must_change_password')) {
                $user->must_change_password = false;
            }
        });

        static::creating(function (User $user) {
            $user->account_uid = (string) Str::uuid();
            if (! is_string($user->browser_session_version) || $user->browser_session_version === '') {
                $user->browser_session_version = Str::random(32);
            }
        });

        // A personal address book is private to one user and readable by nobody
        // else, so it has no meaning once that user is gone — it just becomes a
        // row labelled "unknown" that no permission check can ever reach.
        // Cleared here rather than in the console so it holds for every deletion
        // path, including artisan and future callers.
        //
        // Shared books are deliberately left alone: their access comes from
        // rules, not ownership, so they keep working for everyone they were
        // shared with, and an admin can still manage them.
        static::deleting(function (User $user) {
            AddressBookRule::where('subject_type', 'user')->where('subject_id', $user->id)->delete();
            AddressBook::where('owner_user_id', $user->id)
                ->where('is_personal', true)
                ->get()
                ->each(function (AddressBook $book) {
                    $book->entries()->delete();
                    $book->tags()->delete();
                    $book->rules()->delete();
                    $book->delete();
                });
        });

        static::deleted(fn () => Strategy::recomputeAll());
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** 2FA recovery codes (single-use, bcrypt-hashed). */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(TwoFactorRecoveryCode::class);
    }

    /** Has this user completed 2FA enrollment? */
    public function hasTwoFactorEnabled(): bool
    {
        return (bool) $this->totp_enabled;
    }

    /** Unused recovery codes remaining for this user. */
    public function unusedRecoveryCodesCount(): int
    {
        return $this->recoveryCodes()->whereNull('used_at')->count();
    }

    /**
     * Wipe all 2FA state (secret, flags, replay pointer, recovery codes).
     * Used by admin "Reset 2FA", the break-glass CLI, and self-disable.
     */
    public function clearTwoFactor(): void
    {
        $this->recoveryCodes()->delete();
        $this->forceFill([
            'totp_secret' => null,
            'totp_enabled' => false,
            'totp_confirmed_at' => null,
            'totp_last_timestep' => null,
        ])->save();
    }

    /** Browsers allowed to skip the emailed sign-in code (PLAN D1). */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function clientTokens(): HasMany
    {
        return $this->hasMany(ClientToken::class);
    }

    /** Admin automation API tokens this user created. */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    /** User groups this user belongs to (many-to-many). */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user');
    }

    /** Device groups this (non-admin) user has been granted console access to. */
    public function deviceGroups(): BelongsToMany
    {
        return $this->belongsToMany(DeviceGroup::class);
    }

    public function displayName(): string
    {
        return $this->name ?: $this->username;
    }

    /**
     * Was this account created by the identity provider (PLAN D3)?
     *
     * Such accounts hold a random unusable password and must never be able to
     * sign in with one. An account that existed locally and was later LINKED to
     * an SSO identity stays `local` and keeps its password — that is the way
     * back in when the IdP is unavailable.
     */
    public function isSsoProvisioned(): bool
    {
        return $this->auth_provider === 'oidc';
    }

    /** Is this account linked to an SSO identity (provisioned or linked)? */
    public function isSsoLinked(): bool
    {
        return $this->oidc_sub !== null && $this->oidc_sub !== '';
    }

    /** Called in the same transaction as the credential or mailbox change. */
    public function discardUnusedPasswordResets(): void
    {
        PasswordReset::where('user_id', $this->id)->whereNull('used_at')->delete();
    }

    /**
     * End every way this account is currently authenticated.
     *
     * Used by an administrator's "force logout", and by a password reset — a
     * reset is the recovery path for a compromised account, so leaving the
     * attacker's session or client token alive would defeat it.
     */
    public function revokeAllAccess(): array
    {
        return DB::transaction(function () {
            $this->revokeBrowserSessions();
            $this->discardUnusedPasswordResets();
            $clients = $this->clientTokens()->delete();
            $api = $this->apiTokens()->delete();
            $links = DeviceShare::where('user_id', $this->id);
            $shares = (clone $links)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DeviceShareSession::whereNull('ended_at')
                ->whereIn('device_share_id', $links->select('id'))
                ->update(['ended_at' => now()]);

            return ['client_tokens' => $clients, 'api_tokens' => $api, 'shares' => $shares];
        });
    }

    /** Lock the actor, targets and possible successors in one order inside the caller's transaction. */
    public static function lockForAdministration(User $actor, array $ids): Collection
    {
        $users = self::query()->whereIn('id', [$actor->id, ...$ids])
            ->orWhere('is_admin', true)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $current = $users->get($actor->id);
        abort_unless($current?->is_active && ! $current->isSsoPending()
            && $current->consoleAllows('user', 'rw')
            && $current->browser_session_version === $actor->browser_session_version, 403);

        return $users;
    }

    /** Call before changing the locked target's role, active flag or existence. */
    public function ensureAdminRemains(Collection $lockedUsers): void
    {
        if ($this->is_admin && $this->is_active && ! $this->isSsoPending()
            && ! $lockedUsers->contains(fn (User $u) => $u->id !== $this->id
                && $u->is_admin && $u->is_active && ! $u->isSsoPending())) {
            throw ValidationException::withMessages(['is_admin' => __('users.last_admin')]);
        }
    }

    public function revokeBrowserSessions(): void
    {
        // A deleted database session may be written again by an in-flight
        // request. The version check also covers file and cache sessions.
        $this->browser_session_version = Str::random(32);
        $this->setRememberToken(Str::random(60));
        $this->saveOrFail();
        DB::table('sessions')->where('user_id', $this->id)->delete();
        $this->trustedDevices()->delete();
    }

    // Never import a browser login from a backup, even on repeated restores.
    public static function revokeRestoredBrowserSessions(): void
    {
        DB::table('users')->update([
            'browser_session_version' => Str::random(32),
            'remember_token' => null,
        ]);
        DB::table('sessions')->delete();
        DB::table('trusted_devices')->delete();
    }

    /** Is this account waiting for an administrator to approve its SSO sign-up? */
    public function isSsoPending(): bool
    {
        return $this->oidc_status === 'pending';
    }

    /**
     * Admins see the whole fleet; everyone else is scoped.
     *
     * PLAN D4 deliberately does NOT consult the delegated role here. Roles gate
     * console areas and verbs; row visibility stays with the device-group and
     * ownership grants, so a role can never widen the fleet a user can see.
     */
    public function seesAllDevices(): bool
    {
        return (bool) $this->is_admin;
    }

    /** Delegated admin role (PLAN D4); null = the legacy standard-user baseline. */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * The single authorisation entry point for console areas (PLAN D4).
     *
     * Super-admins pass everything. A role-holder is answered by their matrix.
     * A user with no role falls back to Permissions::LEGACY_USER, which encodes
     * exactly what a non-admin could do before roles existed — that fallback is
     * why an install with no roles behaves identically after this change.
     *
     * This answers "may you use this screen/verb", never "which rows do you
     * see" — see seesAllDevices() and Device::scopeVisibleTo for that axis.
     */
    public function consoleAllows(string $resource, string $level = 'r'): bool
    {
        if ($this->is_admin) {
            return true;
        }

        return $this->role
            ? $this->role->allows($resource, $level)
            : Permissions::satisfies(Permissions::LEGACY_USER[$resource] ?? 'none', $level);
    }

    /** Effective level for a console area, used to clamp what this user can hand out. */
    public function consoleLevel(string $resource): string
    {
        if ($this->is_admin) {
            return 'rw';
        }

        return $this->role
            ? $this->role->levelFor($resource)
            : (Permissions::LEGACY_USER[$resource] ?? 'none');
    }

    /** User-group ids this user belongs to. @return array<int,int> */
    public function userGroupIds(): array
    {
        return $this->groups()->pluck('user_groups.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Device-group ids this user may see: the UNION of their per-user grants
     * (device_group_user), the grants of every user group they belong to
     * (device_group_user_group), and any device-group "accessed from" grant in
     * group_accesses whose accessor is this user or one of their user groups
     * (PLAN B4).
     *
     * @return array<int,int>
     */
    public function accessibleDeviceGroupIds(): array
    {
        $direct = $this->deviceGroups()->pluck('device_groups.id');

        $viaGroups = DB::table('device_group_user_group')
            ->join('user_group_user', 'user_group_user.user_group_id', '=', 'device_group_user_group.user_group_id')
            ->where('user_group_user.user_id', $this->id)
            ->pluck('device_group_user_group.device_group_id');

        $viaAccess = $this->groupAccessTargetIds(GroupAccess::TARGET_DEVICE_GROUP);

        return $direct->merge($viaGroups)->merge($viaAccess)
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Memberships plus user groups explicitly visible through group access. */
    public function visibleUserGroupIds(): array
    {
        $accessed = $this->groupAccessTargetIds(GroupAccess::TARGET_USER_GROUP)
            ->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$this->userGroupIds(), ...$accessed]));
    }

    /**
     * User ids visible to this user in group-mate contexts (/api/users): self,
     * plus the members of every user group they belong to, plus the members of
     * any user group "accessed from" this user or one of their groups via
     * group_accesses (PLAN B4). Device visibility deliberately stays folder-based
     * (Device::scopeVisibleTo) — being a group-mate never exposes a peer's
     * personally-owned devices.
     *
     * @return array<int,int>
     */
    public function visibleUserIds(): array
    {
        $groupIds = $this->visibleUserGroupIds();

        $ids = [$this->id];
        if ($groupIds !== []) {
            $ids = array_merge($ids, DB::table('user_group_user')
                ->whereIn('user_group_id', $groupIds)
                ->pluck('user_id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Target ids of the given type granted to this user via group_accesses,
     * where the accessor is this user directly or any user group they belong to.
     *
     * @return Collection<int,int>
     */
    protected function groupAccessTargetIds(string $targetType)
    {
        $groupIds = $this->userGroupIds();

        return GroupAccess::query()
            ->where('target_type', $targetType)
            ->where(function ($q) use ($groupIds) {
                $q->where(fn ($q) => $q
                    ->where('accessor_type', GroupAccess::ACCESSOR_USER)
                    ->where('accessor_id', $this->id));
                if ($groupIds !== []) {
                    $q->orWhere(fn ($q) => $q
                        ->where('accessor_type', GroupAccess::ACCESSOR_USER_GROUP)
                        ->whereIn('accessor_id', $groupIds));
                }
            })
            ->pluck('target_id');
    }
}
