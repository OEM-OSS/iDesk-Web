<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ConsoleAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Shared by the console and the administration API, including direct Livewire calls. */
final class BookGrants
{
    public static function save(
        User $actor,
        AddressBook $book,
        array $data,
        ?int $ruleId = null,
        string $subjectField = 'subject_id',
    ): AddressBookRule {
        return DB::transaction(function () use ($actor, $book, $data, $ruleId, $subjectField) {
            [$user, $current, $rights] = self::lock($actor, $book);
            $rule = $ruleId === null
                ? new AddressBookRule(['address_book_id' => $current->id])
                : self::existing($current, $user, $ruleId, $rights);
            unset($data['address_book_id']);
            $rule->fill($data);
            if ($rule->subject_type === 'everyone') {
                $rule->subject_id = null;
            }
            AddressBookRule::validateSubject($user, $rule->subject_type, $rule->subject_id, $subjectField);
            $rule->assertConsistent($subjectField === 'subject_id' ? 'permission' : 'rulePermission');
            abort_unless($rule->within($rights), 403);
            $rule->saveOrFail();
            self::audit($user, $current, $rule, $ruleId === null ? 'add' : 'update');

            return $rule;
        }, 3);
    }

    public static function remove(User $actor, AddressBook $book, int $ruleId): void
    {
        DB::transaction(function () use ($actor, $book, $ruleId) {
            [$user, $current, $rights] = self::lock($actor, $book);
            $rule = self::existing($current, $user, $ruleId, $rights);
            $rule->delete();
            self::audit($user, $current, $rule, 'delete');
        }, 3);
    }

    private static function lock(User $actor, AddressBook $book): array
    {
        $user = User::query()->lockForUpdate()->findOrFail($actor->id);
        $current = AddressBook::query()->lockForUpdate()->findOrFail($book->id);
        $rights = $current->rightsFor($user);
        abort_unless(! $current->is_personal && $user->consoleAllows('address_book', 'rw')
            && $rights['can_delegate'], 403);

        return [$user, $current, $rights];
    }

    private static function existing(AddressBook $book, User $actor, int $id, array $rights): AddressBookRule
    {
        $rule = $book->rules()->visibleTo($actor)->lockForUpdate()->findOrFail($id);
        abort_unless($rule->within($rights), 403);

        return $rule;
    }

    private static function audit(User $actor, AddressBook $book, AddressBookRule $rule, string $verb): void
    {
        ConsoleAudit::record('address-book.rule-'.$verb, sprintf(
            'Book %d rule %d %s %s %s level %d (%s)', $book->id, $rule->id, $verb,
            $rule->subject_type, $rule->subject_id ?? 'all', $rule->permission,
            implode(', ', array_keys(array_filter($rule->capabilities()))),
        ), 'address_book', $book->guid, $actor);
    }
}
