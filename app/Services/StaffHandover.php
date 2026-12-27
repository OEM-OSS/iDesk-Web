<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\DeviceShareSession;
use App\Models\GroupAccess;
use App\Models\OidcAuthRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Personnel changes affect multiple scopes and require an active administrator. */
final class StaffHandover
{
    public static function run(User $actor, int $from, ?int $to, bool $offboard): array
    {
        abort_unless($actor->is_admin && $actor->id !== $from, 403);
        if ((! $offboard && $to === null) || $from === $to) {
            throw ValidationException::withMessages(['successor_id' => __('users.invalid_successor')]);
        }

        return DB::transaction(function () use ($actor, $from, $to, $offboard) {
            // All paths lock users first and in the same order. Retry the whole
            // transaction on contention, including audit records and ACL removal.
            $users = User::query()->whereIn('id', array_filter([$actor->id, $from, $to]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $admin = $users->get($actor->id);
            abort_unless($admin?->is_admin && $admin->is_active && ! $admin->isSsoPending(), 403);
            $source = $users->get($from);
            abort_unless($source, 404);
            $next = $to === null ? null : $users->get($to);
            if ($to !== null && (! $next?->is_active || $next->isSsoPending())) {
                throw ValidationException::withMessages(['successor_id' => __('users.invalid_successor')]);
            }

            $result = [
                'from' => $from, 'to' => $to, 'devices' => 0, 'books' => 0,
                'offboarded' => $offboard, 'rotate_book_ids' => self::affectedBooks($source),
            ];
            if ($next) {
                Device::withTrashed()->where('user_id', $from)->lockForUpdate()
                    ->chunkById(100, function ($devices) use ($to, $admin, &$result) {
                        foreach ($devices as $device) {
                            DeviceOwnership::setLocked($device, $to, $admin, 'staff handover');
                            $result['devices']++;
                        }
                    });
                $result['books'] = AddressBook::query()->where('owner_user_id', $from)
                    ->where('is_personal', false)->update(['owner_user_id' => $to]);
                ConsoleAudit::record('user.handover', sprintf(
                    'Owner %d -> %d, %d devices, %d shared books', $from, $to, $result['devices'], $result['books'],
                ), 'user', (string) $from, $admin);
            }
            if ($offboard) {
                $result += self::revoke($source);
                ConsoleAudit::record('user.offboard', sprintf(
                    'Disabled user %d, %d client tokens, %d API tokens, %d memberships, %d rules, %d links. Review %d books for rotation',
                    $from, $result['client_tokens'], $result['api_tokens'], $result['memberships'],
                    $result['rules'], $result['shares'], count($result['rotate_book_ids']),
                ), 'user', (string) $from, $admin);
            }

            return $result;
        }, 3);
    }

    /** Include legacy read grants. Old clients could have received the password. */
    private static function affectedBooks(User $source): array
    {
        $groups = $source->userGroupIds();

        return AddressBook::query()->where('is_personal', false)
            ->where(fn ($q) => $q->whereNotNull('default_password_enc')
                ->orWhereHas('entries', fn ($e) => $e->whereNotNull('password_enc')))
            ->when(! $source->is_admin, fn ($q) => $q->where(fn ($b) => $b->where('owner_user_id', $source->id)
                ->orWhereHas('rules', fn ($r) => $r->where(fn ($rule) => $rule->where('subject_type', 'everyone')
                    ->orWhere(fn ($u) => $u->where('subject_type', 'user')->where('subject_id', $source->id))
                    ->orWhere(fn ($g) => $g->where('subject_type', 'group')->whereIn('subject_id', $groups))))))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private static function revoke(User $source): array
    {
        $id = $source->id;
        $tokens = $source->clientTokens()->count();
        $source->is_active = false;
        $source->is_admin = false;
        $source->role_id = null;
        $source->revokeAllAccess();
        $api = $source->apiTokens()->delete();
        $memberships = $source->groups()->detach() + $source->deviceGroups()->detach();
        $rules = AddressBookRule::where('subject_type', 'user')->where('subject_id', $id)->delete();
        GroupAccess::purgeFor(GroupAccess::ACCESSOR_USER, $id);
        OidcAuthRequest::where('user_id', $id)->delete();
        DB::table('password_resets')->where('user_id', $id)->delete();
        if ($source->email) {
            DB::table('password_reset_tokens')->where('email', $source->email)->delete();
        }
        DB::table('invitations')->whereNull('accepted_at')
            ->where(function ($q) use ($source) {
                $q->where('invited_by', $source->id)->orWhere('username', $source->username);
                if ($source->email) {
                    $q->orWhere('email', $source->email);
                }
            })->delete();
        $shares = DeviceShare::where('user_id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        DeviceShareSession::whereNull('ended_at')
            ->whereIn('device_share_id', DeviceShare::where('user_id', $id)->select('id'))
            ->update(['ended_at' => now()]);

        return [
            'client_tokens' => $tokens, 'api_tokens' => $api, 'memberships' => $memberships,
            'rules' => $rules, 'shares' => $shares,
        ];
    }
}
