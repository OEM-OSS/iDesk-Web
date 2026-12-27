<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

#[Fillable(['address_book_id', 'rustdesk_id', 'alias', 'note', 'hostname', 'platform', 'username', 'password_enc', 'hash', 'login_name', 'force_always_relay', 'rdp_port', 'rdp_username', 'tag_ids'])]
#[Hidden(['password_enc', 'hash'])]
class AddressBookEntry extends Model
{
    /** The client's note field has no limit; ours keeps a sync from failing on a huge one. */
    public const NOTE_MAX = 2000;

    protected function casts(): array
    {
        return [
            'device_id' => 'integer',
            'device_linked' => 'boolean',
            'force_always_relay' => 'boolean',
            'tag_ids' => 'array',
        ];
    }

    /** A note as stored: trimmed, cut to NOTE_MAX, null when empty. */
    public static function cleanNote(mixed $note): ?string
    {
        $note = mb_substr(trim((string) $note), 0, self::NOTE_MAX);

        return $note === '' ? null : $note;
    }

    protected static function booted(): void
    {
        static::saving(function (self $entry) {
            // Only the server resolves references. Metadata edits never rebind a
            // retired entry to a different machine that now advertises its ID.
            if ($entry->exists && ! $entry->isDirty('rustdesk_id')) {
                return;
            }
            $id = trim((string) $entry->rustdesk_id);
            $entry->rustdesk_id = $id;
            $device = Device::withTrashed()->where('rustdesk_id', $id)->first(['id', 'rustdesk_id']);
            $entry->device_id = $device?->rustdesk_id === $id ? $device->id : null;
            $entry->device_linked = $entry->device_id !== null;
        });
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public static function registerDevice(Device $device): void
    {
        $pending = DB::table('address_book_entries')->where('rustdesk_id', $device->rustdesk_id)
            ->whereNull('device_id')->where('device_linked', false);
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $pending->whereRaw('CAST(rustdesk_id AS BINARY) = ?', [$device->rustdesk_id]);
        }
        $pending->update(['device_id' => $device->id, 'device_linked' => true]);
    }

    /** Backfill old archives and detach mismatched foreign keys without rebinding them. */
    public static function reconcileDevices(): void
    {
        DB::table('address_book_entries')->select('id', 'device_id', 'device_linked', 'rustdesk_id')
            ->chunkById(250, function ($rows) {
                $devices = DB::table('devices')->whereIn('rustdesk_id', $rows->pluck('rustdesk_id'))
                    ->pluck('id', 'rustdesk_id');
                foreach ($rows as $row) {
                    $candidate = $devices->get($row->rustdesk_id);
                    $linked = $row->device_id !== null || $row->device_linked;
                    if ($linked && (int) $row->device_id !== (int) $candidate) {
                        $candidate = null;
                    }
                    $bound = $linked || $candidate !== null;
                    if ((int) $row->device_id !== (int) $candidate || (bool) $row->device_linked !== $bound) {
                        DB::table('address_book_entries')->where('id', $row->id)
                            ->update(['device_id' => $candidate, 'device_linked' => $bound]);
                    }
                }
            });
    }

    public function addressBook(): BelongsTo
    {
        return $this->belongsTo(AddressBook::class);
    }

    /**
     * Resolve only after an explicit credential-use check for this book.
     * Older API versions stored an encrypted empty override when clearing it.
     *
     * @return array{password: string, inherited: bool}|null
     */
    public function sharedPassword(AddressBook $book): ?array
    {
        if ($book->is_personal || (int) $this->address_book_id !== (int) $book->id) {
            return null;
        }

        try {
            if ($this->password_enc !== null) {
                $password = Crypt::decryptString($this->password_enc);
                if ($password !== '') {
                    return ['password' => $password, 'inherited' => false];
                }
            }

            if ($book->default_password_enc === null) {
                return null;
            }
            $password = Crypt::decryptString($book->default_password_enc);

            return $password === '' ? null : ['password' => $password, 'inherited' => true];
        } catch (DecryptException) {
            // A damaged or foreign override must never select the default.
            return null;
        }
    }

    /** See Device::canBeControlled(). Clients sync the platform as "iOS". */
    public function canBeControlled(): bool
    {
        return strtolower(trim((string) $this->platform)) !== 'ios';
    }
}
