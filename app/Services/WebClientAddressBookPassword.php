<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\User;

/** Prefer a permitted explicit credential, then a book default, then the user's own entry. */
class WebClientAddressBookPassword
{
    public static function enabled(): bool
    {
        return (bool) config('idesk.native_webclient')
            && (bool) config('idesk.webclient_address_book_passwords');
    }

    /**
     * The entry whose password $user may use for $peerId, or null. A shared
     * book's escrowed password wins over the user's own personal-book hash:
     * it is the one an administrator keeps current. Among several shared
     * books, the oldest entry wins, so the choice is stable; an entry's own
     * password wins over a book's default password. Entries with nothing
     * usable (blank or undecryptable password, malformed hash) are skipped,
     * so the page can fall back to a manual login.
     */
    public static function entryFor(User $user, string $peerId, ?string $guid = null): ?AddressBookEntry
    {
        if ($peerId === '' || ! $user->is_active || $user->isSsoPending() || ! $user->consoleAllows('address_book')) {
            return null;
        }

        $groupIds = null;
        $personal = null;
        $byDefault = null;

        $entries = AddressBookEntry::query()
            ->where('rustdesk_id', $peerId)
            ->where(fn ($q) => $q->whereNotNull('password_enc')
                ->orWhere(fn ($q) => $q->whereNotNull('hash')->where('hash', '!=', ''))
                ->orWhereHas('addressBook', fn ($q) => $q->whereNotNull('default_password_enc')))
            ->when($guid !== null, fn ($q) => $q->whereHas('addressBook', fn ($b) => $b->where('guid', $guid)))
            ->with(['addressBook.rules', 'device'])
            ->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $book = $entry->addressBook;
            if (! $book instanceof AddressBook || $entry->rustdesk_id !== $peerId
                || ($guid !== null && ($book->guid !== $guid || $book->is_personal))) {
                continue;
            }

            if ($book->is_personal) {
                // Only the owner's own book: a personal hash is that person's
                // remembered credential, not something to share (admins
                // included, even for an orphaned book).
                if ($personal === null && (int) $book->owner_user_id === (int) $user->id
                    && (! $entry->device_linked || BookAccess::validTarget($entry, $peerId))
                    && self::personalHashBytes($entry) !== null) {
                    $personal = $entry;
                }

                continue;
            }

            $groupIds ??= $user->is_admin
                ? []
                : array_map('intval', $user->groups()->pluck('user_groups.id')->all());

            $rights = $book->rightsFor($user, $groupIds);
            if (! $rights['can_connect'] || ! $rights['can_use_credential'] || ! BookAccess::validTarget($entry, $peerId)) {
                continue;
            }

            $credential = $entry->sharedPassword($book);
            if ($credential === null) {
                continue;
            }
            if (! $credential['inherited']) {
                return $entry;
            }

            $byDefault ??= $entry;
        }

        return $byDefault ?? $personal;
    }

    private static function personalHashBytes(AddressBookEntry $entry): ?string
    {
        $bytes = base64_decode((string) $entry->hash, true);

        return is_string($bytes) && strlen($bytes) === 32 ? $bytes : null;
    }
}
