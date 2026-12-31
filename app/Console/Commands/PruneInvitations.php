<?php

namespace App\Console\Commands;

use App\Models\Invitation;
use App\Models\TrustedDevice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Credential expiry is independent of the log retention policy. */
class PruneInvitations extends Command
{
    protected $aliases = ['cortendesk:prune-invitations'];

    protected $signature = 'idesk:prune-invitations {--days=30 : Keep accepted invitations this long}';

    protected $description = 'Delete old invitations, expired credentials and ended share sessions';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));
        $now = now()->toImmutable();
        $weekAgo = $now->subDays(7);

        $expired = Invitation::query()
            ->whereNull('accepted_at')
            ->where('expires_at', '<', $now)
            ->delete();

        $accepted = Invitation::query()
            ->whereNotNull('accepted_at')
            ->where('accepted_at', '<', $now->subDays($days))
            ->delete();

        $devices = TrustedDevice::query()
            ->where('expires_at', '<', $now)
            ->delete();

        $oidc = PruneLogs::deleteInBatches(DB::table('oidc_auth_requests')
            ->where('expires_at', '<', $now->subDay()));

        $resets = PruneLogs::deleteInBatches(DB::table('password_resets')
            ->where(fn ($query) => $query->where('expires_at', '<', $weekAgo)
                ->orWhere('used_at', '<', $weekAgo)));

        // The framework's reset table is keyed by email, not a numeric id.
        $minutes = max(0, (int) config('auth.passwords.users.expire', 60));
        $resetTokens = DB::table('password_reset_tokens')
            ->where('created_at', '<', $now->subMinutes($minutes))
            ->delete();

        $clients = PruneLogs::deleteInBatches(DB::table('client_tokens')
            ->where('expires_at', '<', $weekAgo));

        DB::table('device_ticket_revocations')->where('expires_at', '<', $now)->delete();

        $shares = PruneLogs::deleteInBatches(DB::table('device_share_sessions')
            ->where('ended_at', '<', $now->subDays(30)));

        $this->info("Pruned {$expired} expired and {$accepted} accepted invitation(s), {$devices} trusted device(s).");
        $this->info("Pruned {$oidc} OIDC requests, {$resets} password resets, {$resetTokens} reset tokens, {$clients} client tokens and {$shares} share sessions.");

        return self::SUCCESS;
    }
}
