<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\User;

/** Resolve the target and the grants anew at each point of use. */
final class BookAccess
{
    public const CHALLENGE_RULES = ['required', 'string', 'max:128', 'regex:/^[\x21-\x7E]+$/D'];

    /** @return array{AddressBookEntry, array} */
    public static function connection(User $actor, string $guid, string $id): array
    {
        $book = AddressBook::query()->where('guid', $guid)->where('is_personal', false)->first();
        abort_unless($book && $book->guid === $guid, 403);
        $rights = $book->rightsFor($actor);
        abort_unless($rights['can_connect'], 403);
        $entry = $book->entries()->where('rustdesk_id', $id)->with('device')->first();
        abort_unless($entry && self::validTarget($entry, $id), 403);
        $entry->setRelation('addressBook', $book);

        return [$entry, $rights];
    }

    public static function validTarget(AddressBookEntry $entry, string $id): bool
    {
        $target = $entry->device;

        return $entry->rustdesk_id === $id && $entry->canBeControlled()
            && $target !== null && $target->id === $entry->device_id
            && $target->rustdesk_id === $id && trim((string) $target->uuid) !== ''
            && $target->status === Device::STATUS_ACTIVE && $target->canBeControlled();
    }

    /**
     * The protocol consumes SHA256(h1 || challenge). Never export the reusable
     * password, h1, ciphertext or request data to a client or to the audit log.
     */
    public static function answer(
        User $actor,
        AddressBookEntry $entry,
        string $salt,
        string $challenge,
        string $channel,
    ): ?string {
        $book = $entry->addressBook;
        $rights = $book?->rightsFor($actor);
        if (! $rights || ! $rights['can_connect'] || ! $rights['can_use_credential']) {
            return null;
        }

        if ($book->is_personal) {
            if ((int) $book->owner_user_id !== (int) $actor->id
                || ($entry->device_linked && ! self::validTarget($entry, $entry->rustdesk_id))) {
                return null;
            }
            $h1 = base64_decode((string) $entry->hash, true);
            if (! is_string($h1) || strlen($h1) !== 32) {
                return null;
            }
        } else {
            if (! self::validTarget($entry, $entry->rustdesk_id)) {
                return null;
            }
            $password = $entry->sharedPassword($book)['password'] ?? null;
            if ($password === null) {
                return null;
            }
            $h1 = hash('sha256', $password.$salt, true);
        }

        self::record($actor, $entry, $channel, 'address-book.password-use');

        return hash('sha256', $h1.$challenge);
    }

    public static function record(User $actor, AddressBookEntry $entry, string $channel, string $action = 'address-book.connect'): void
    {
        ConsoleAudit::record($action, sprintf(
            '%s authorization for %s from address book "%s" (#%d)', $channel, $entry->rustdesk_id,
            $entry->addressBook->name, $entry->address_book_id,
        ), 'device', $entry->rustdesk_id, $actor);
    }
}
