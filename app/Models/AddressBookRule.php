<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['address_book_id', 'subject_type', 'subject_id', 'permission'])]
class AddressBookRule extends Model
{
    public const PERM_READ = 1;
    public const PERM_READ_WRITE = 2;
    public const PERM_FULL = 3;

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
