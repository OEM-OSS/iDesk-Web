<?php

namespace App\Services;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Called inside the same transaction as the device write. Callers scope and lock existing rows. */
final class DeviceOwnership
{
    public static function eligible(int $id): bool
    {
        $user = User::query()->lockForUpdate()->find($id);

        return $user && $user->is_active && ! $user->isSsoPending();
    }

    public static function action(?int $from, ?int $to): ?string
    {
        return match (true) {
            $from === $to => null,
            $from === null => 'device.bind',
            $to === null => 'device.unbind',
            default => 'device.transfer',
        };
    }

    /** Record real owner changes only. The first authenticated enrollment has no console session. */
    public static function record(Device $device, ?int $from, User $actor, string $source): void
    {
        $to = $device->user_id === null ? null : (int) $device->user_id;
        $action = self::action($from, $to);
        if ($action !== null) {
            ConsoleAudit::record($action, sprintf('Device %s owner %s -> %s (%s)',
                $device->rustdesk_id, $from ?? 'none', $to ?? 'none', $source),
                'device', $device->rustdesk_id, $actor);
        }
    }

    /** Keep model events (including strategy resolution) and the audit in the same transaction. */
    public static function setLocked(Device $device, ?int $to, User $actor, string $source): void
    {
        $from = $device->user_id === null ? null : (int) $device->user_id;
        if ($from === $to) {
            return;
        }

        $device->user_id = $to;
        $device->saveOrFail();
        self::record($device, $from, $actor, $source);
    }

    /** A delegated user manager must not release devices outside their visibility by deleting a user. */
    public static function deleteUser(User $user, User $actor, string $source): void
    {
        DB::transaction(function () use ($user, $actor, $source) {
            $locked = User::lockForAdministration($actor, [$user->id]);
            $actor = $locked->get($actor->id);
            $target = $locked->get($user->id);
            abort_unless($target, 404);
            abort_if($target->is($actor) || (! $actor->is_admin && ($target->is_admin || $target->role_id !== null)), 403);
            $target->ensureAdminRemains($locked);
            $owned = Device::withTrashed()->where('user_id', $target->id);
            if (! $actor->is_admin) {
                $permitted = Device::withTrashed()->visibleWithTrashed($actor)->select('id');
                abort_if((clone $owned)->whereNotIn('id', $permitted)->exists(), 403);
            }

            $owned->lockForUpdate()->chunkById(100, function ($devices) use ($actor, $source) {
                foreach ($devices as $device) {
                    self::setLocked($device, null, $actor, $source);
                }
            });
            $target->delete();
            ConsoleAudit::record('user.delete', 'Deleted user '.$target->username.' ('.$source.')',
                'user', $target->username, $actor);
        }, 3);
    }
}
