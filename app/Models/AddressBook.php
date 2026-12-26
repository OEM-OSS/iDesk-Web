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
     *   PERM_FULL (3)       = manage entries + tags + rules
     *
     * Owners (and admins) always have full control; personal books are private
     * to their owner. Callers evaluating many books may pass the user's group
     * ids once to avoid repeating the same membership query for every book.
     *
     * @param  array<int, int|string>|null  $groupIds
     */
    public function permissionFor(User $user, ?array $groupIds = null): int
    {
        if ($this->is_personal) {
            if ($this->owner_user_id === $user->id) {
                return AddressBookRule::PERM_FULL;
            }

            // An orphaned book — its owner was deleted before the cleanup in
            // User::booted existed — has no privacy left to protect and, without
            // this, no permission check anywhere can reach it. It stayed listed
            // as "unknown" and could never be removed by anyone. Admins only:
            // a live user's personal book remains private to them.
            return $user->is_admin && $this->isOrphaned() ? AddressBookRule::PERM_FULL : 0;
        }

        if ($this->owner_user_id === $user->id || $user->is_admin) {
            return AddressBookRule::PERM_FULL;
        }

        $groupIds = array_map(
            'intval',
            $groupIds ?? $user->groups()->pluck('user_groups.id')->all(),
        );

        return (int) $this->rules
            ->filter(function (AddressBookRule $rule) use ($user, $groupIds) {
                return match ($rule->subject_type) {
                    'everyone' => true,
                    'user' => (int) $rule->subject_id === $user->id,
                    'group' => in_array((int) $rule->subject_id, $groupIds, true),
                    default => false,
                };
            })
            ->max('permission');
    }

    /** List only books with at least read access under permissionFor(). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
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
                        ->where('permission', '>=', AddressBookRule::PERM_READ)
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
