<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// AddressBookRule constants are referenced in permissionFor().

#[Fillable(['guid', 'name', 'owner_user_id', 'is_personal', 'note', 'default_password_enc'])]
#[Hidden(['default_password_enc'])]
class AddressBook extends Model
{
    private const PERSONAL_NAME = 'My address book';

    protected static function booted(): void
    {
        static::creating(function (self $ab) {
            $ab->guid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'is_personal' => 'boolean',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AddressBookEntry::class);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(AddressBookRule::class);
    }

    public static function personalFor(User $user): self
    {
        // Keep the oldest GUID stable if older releases created duplicates.
        // Never discard another book's entries, credentials or sharing rules.
        return self::ownedPersonal($user)->first() ?? self::ensurePersonal($user);
    }

    private static function ownedPersonal(User $user): Builder
    {
        return static::where('owner_user_id', $user->id)->where('is_personal', true)->orderBy('id');
    }

    /** Both the first client request and explicit API creation take this lock. */
    public static function ensurePersonal(User $user, array $attributes = []): self
    {
        return DB::transaction(function () use ($user, $attributes) {
            if (DB::getDriverName() === 'sqlite') {
                // SQLite ignores FOR UPDATE. Acquire its write lock before
                // reading the candidate set, without touching updated_at.
                DB::table('users')->where('id', $user->id)->update(['id' => DB::raw('id')]);
            }
            User::query()->lockForUpdate()->findOrFail($user->id);

            return self::ownedPersonal($user)->lockForUpdate()->first() ?? static::create([
                'owner_user_id' => $user->id,
                'is_personal' => true,
                'name' => $attributes['name'] ?? self::PERSONAL_NAME,
                'note' => $attributes['note'] ?? null,
            ]);
        }, 3);
    }

    public function hasDefaultPersonalName(): bool
    {
        return $this->is_personal && $this->name === self::PERSONAL_NAME;
    }

    /** The stored name also goes to clients and must not depend on the console locale. */
    public function displayName(): string
    {
        return $this->hasDefaultPersonalName() ? __('address_books.my_address_book') : $this->name;
    }

    /**
     * Does this book's owner no longer exist?
     *
     * Uses the relation rather than a fresh query so an eager-loaded list (the
     * console loads `owner` for the name column) costs nothing extra.
     */
    public function isOrphaned(): bool
    {
        return $this->owner === null;
    }

    /**
     * Effective permission tier of $user on this book (PLAN B4). This is the
     * single source of truth shared by the console (AddressBookManager) and the
     * client AB API so ro / rw / full is enforced consistently.
     *
     *   0 = no access
     *   PERM_READ (1)       = view only
     *   PERM_READ_WRITE (2) = manage entries (peers)
     *   PERM_FULL (3)       = manage entries + tags (rules need can_delegate)
     *
     * Owners (and admins) always have full control; personal books are private
     * to their owner. Callers evaluating many books may pass the user's group
     * ids once to avoid repeating the same membership query for every book.
     *
     * @param  array<int, int|string>|null  $groupIds
     */
    public function permissionFor(User $user, ?array $groupIds = null): int
    {
        return $this->rightsFor($user, $groupIds)['permission'];
    }

    /** Evaluate all independent sources. No numeric tier implies credential access. */
    public function rightsFor(User $user, ?array $groupIds = null): array
    {
        $none = ['permission' => 0] + array_fill_keys(AddressBookRule::CAPABILITIES, false);
        if ($user->is_active === false || $user->isSsoPending()) {
            return $none;
        }
        $owner = (int) $this->owner_user_id === (int) $user->id;
        if ($this->is_personal) {
            if (! $owner && (! $user->is_admin || ! $this->isOrphaned())) {
                return $none;
            }

            // An orphan may be cleaned up, never signed into by the administrator.
            return [
                'permission' => AddressBookRule::PERM_FULL,
                'can_view' => true,
                'can_connect' => $owner,
                'can_use_credential' => $owner,
            ] + $none;
        }
        if ($owner || $user->is_admin) {
            return ['permission' => AddressBookRule::PERM_FULL] + array_fill_keys(AddressBookRule::CAPABILITIES, true);
        }

        $groups = array_map('intval', $groupIds ?? $user->userGroupIds());
        $rights = $none;
        foreach ($this->rules as $rule) {
            if (! $rule->can_view || ! in_array($rule->permission, [1, 2, 3], true)) {
                continue;
            }
            $applies = match ($rule->subject_type) {
                'everyone' => true,
                'user' => (int) $rule->subject_id === (int) $user->id,
                'group' => in_array((int) $rule->subject_id, $groups, true),
                default => false,
            };
            if (! $applies) {
                continue;
            }
            $rights['permission'] = max($rights['permission'], $rule->permission);
            $rights['can_view'] = true;
            $rights['can_connect'] = $rights['can_connect'] || $rule->can_connect;
            $rights['can_use_credential'] = $rights['can_use_credential']
                || ($rule->can_connect && $rule->can_use_credential);
            $rights['can_manage_credential'] = $rights['can_manage_credential']
                || ($rule->permission >= AddressBookRule::PERM_READ_WRITE && $rule->can_manage_credential);
            $rights['can_delegate'] = $rights['can_delegate']
                || ($rule->permission === AddressBookRule::PERM_FULL && $rule->can_delegate);
        }

        return $rights;
    }

    /** Adding a target to a book with a default also assigns that credential. */
    public function canAttach(User $user, ?array $groupIds = null): bool
    {
        return $this->is_personal || $this->default_password_enc === null
            || $this->rightsFor($user, $groupIds)['can_manage_credential'];
    }

    /** Recheck the credential at DELETE time in case another editor just set it. */
    public function removeEntries(User $user, array $ids): int
    {
        $entries = $this->entries()->whereIn('id', $ids);
        if (! $this->is_personal && ! $this->rightsFor($user)['can_manage_credential']) {
            abort_if((clone $entries)->whereNotNull('password_enc')->exists(), 403);
            $entries->whereNull('password_enc');
        }

        return $entries->delete();
    }

    public function assertCredentialManager(User $user): void
    {
        abort_unless(! $this->is_personal && $this->rightsFor($user)['can_manage_credential'], 403);
    }

    public function assertCanDelete(User $user): void
    {
        if (! $this->is_personal) {
            abort_unless($user->is_admin || (int) $this->owner_user_id === (int) $user->id, 403);
        }
    }

    /** List only books with at least read access under permissionFor(). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->is_active === false || $user->isSsoPending()) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->is_admin) {
            // A disabled account still owns its private book. Only a missing
            // owner makes the book available to an admin for cleanup.
            return $query->where(fn (Builder $q) => $q
                ->where('is_personal', false)
                ->orWhere('owner_user_id', $user->id)
                ->orWhereDoesntHave('owner'));
        }

        $groupIds = $user->groups()->pluck('user_groups.id')->all();

        return $query->where(function (Builder $q) use ($user, $groupIds) {
            $q->where('owner_user_id', $user->id)
                ->orWhere(fn (Builder $q) => $q
                    ->where('is_personal', false)
                    ->whereHas('rules', fn (Builder $r) => $r
                        ->where('can_view', true)
                        ->whereBetween('permission', [AddressBookRule::PERM_READ, AddressBookRule::PERM_FULL])
                        ->where(fn (Builder $subjects) => $subjects
                            ->where('subject_type', 'everyone')
                            ->orWhere(fn ($r) => $r->where('subject_type', 'user')->where('subject_id', $user->id))
                            ->orWhere(fn ($r) => $r->where('subject_type', 'group')->whereIn('subject_id', $groupIds))
                        )
                    )
                );
        });
    }
}
