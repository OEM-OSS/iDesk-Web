<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['address_book_id', 'subject_type', 'subject_id', 'permission', 'can_view', 'can_connect', 'can_use_credential', 'can_manage_credential', 'can_delegate'])]
class AddressBookRule extends Model
{
    public const PERM_READ = 1;
    public const PERM_READ_WRITE = 2;
    public const PERM_FULL = 3;

    public const CAPABILITIES = [
        'can_view', 'can_connect', 'can_use_credential', 'can_manage_credential', 'can_delegate',
    ];

    protected $attributes = [
        'can_view' => true,
        'can_connect' => false,
        'can_use_credential' => false,
        'can_manage_credential' => false,
        'can_delegate' => false,
    ];

    protected function casts(): array
    {
        return ['permission' => 'integer'] + array_fill_keys(self::CAPABILITIES, 'boolean');
    }

    /** @return array<string, bool> */
    public function capabilities(): array
    {
        return $this->only(self::CAPABILITIES);
    }

    public function assertConsistent(string $field = 'permission'): void
    {
        if ((! $this->can_view && ($this->can_connect || $this->can_use_credential
                || $this->can_manage_credential || $this->can_delegate))
            || ($this->can_use_credential && ! $this->can_connect)
            || ($this->can_manage_credential && $this->permission < self::PERM_READ_WRITE)
            || ($this->can_delegate && $this->permission !== self::PERM_FULL)) {
            throw ValidationException::withMessages([$field => __('address_books.invalid_capabilities')]);
        }
    }

    /** Reuse for indirect grants through membership of a user group. */
    public function within(array $rights): bool
    {
        if (! $rights['can_delegate'] || $this->permission > $rights['permission']) {
            return false;
        }
        foreach (self::CAPABILITIES as $key) {
            if ($this->{$key} && ! $rights[$key]) {
                return false;
            }
        }

        return true;
    }

    public function addressBook(): BelongsTo
    {
        return $this->belongsTo(AddressBook::class);
    }

    /** Full book control alone does not grant access to the global directories. */
    public static function subjectsFor(User $actor, string $type): Builder
    {
        return match ($type) {
            'user' => User::query()->when(! $actor->consoleAllows('user'),
                fn ($q) => $q->whereIntegerInRaw('id', $actor->visibleUserIds())),
            'group' => UserGroup::query()->when(! $actor->consoleAllows('group'),
                fn ($q) => $q->whereIntegerInRaw('id', $actor->visibleUserGroupIds())),
        };
    }

    public static function validateSubject(User $actor, string $type, ?int $id, string $field = 'subject_id'): void
    {
        if ($type !== 'everyone' && ($id === null || ! self::subjectsFor($actor, $type)->whereKey($id)->exists())) {
            throw ValidationException::withMessages([$field => __('validation.exists', ['attribute' => 'subject'])]);
        }
    }

    /** Restrict the management view only. Existing grants still determine book access. */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->is_admin) {
            return $query;
        }

        return $query->where(function ($q) use ($actor) {
            $q->where('subject_type', 'everyone');
            foreach (['user', 'group'] as $type) {
                $q->orWhere(fn ($rule) => $rule->where('subject_type', $type)
                    ->whereIn('subject_id', self::subjectsFor($actor, $type)->select('id')));
            }
        });
    }
}
