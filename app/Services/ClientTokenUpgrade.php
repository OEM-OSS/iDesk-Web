<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Shared by the forward migration and a return from an older image. */
final class ClientTokenUpgrade
{
    private const BATCH = 200;

    public static function run(): void
    {
        $last = 0;
        do {
            $last = DB::transaction(function () use ($last) {
                $rows = DB::table('client_tokens')->whereNotNull('token')
                    ->where('id', '>', $last)->orderBy('id')->limit(self::BATCH)
                    ->lockForUpdate()->get(['id', 'token']);
                if ($rows->isEmpty()) {
                    return null;
                }

                // One update per batch. Bind only IDs and digests, never the
                // original credentials. Keep below SQLite's parameter limit.
                $bindings = [];
                foreach ($rows as $row) {
                    $bindings[] = $row->id;
                    $bindings[] = $row->token === '' ? null : hash('sha256', $row->token);
                }
                $table = DB::connection()->getQueryGrammar()->wrapTable('client_tokens');
                $cases = str_repeat(' WHEN ? THEN ?', $rows->count());
                $ids = implode(',', array_fill(0, $rows->count(), '?'));
                DB::update("UPDATE {$table} SET token_hash = CASE id{$cases} END, token = NULL WHERE id IN ({$ids})",
                    [...$bindings, ...$rows->pluck('id')]);

                return $rows->last()->id;
            }, 3);
        } while ($last !== null);

        // A browser approval can straddle the upgrade. Preserve a still
        // deliverable result only if its exact credential and owner match.
        DB::table('oidc_auth_requests')->whereNull('client_token_id')->whereNotNull('access_token')
            ->select('id')
            ->chunkById(self::BATCH, function ($ids) {
                DB::transaction(function () use ($ids) {
                    $rows = DB::table('oidc_auth_requests')->whereIn('id', $ids->pluck('id'))
                        ->whereNull('client_token_id')->whereNotNull('access_token')
                        ->lockForUpdate()->get(['id', 'access_token', 'user_id']);
                    $hashes = $rows->map(fn ($row) => hash('sha256', $row->access_token));
                    $tokens = DB::table('client_tokens')->whereIn('token_hash', $hashes)
                        ->lockForUpdate()->get(['id', 'user_id', 'token_hash'])->keyBy('token_hash');
                    foreach ($rows as $row) {
                        $token = $tokens->get(hash('sha256', $row->access_token));
                        $request = DB::table('oidc_auth_requests')->where('id', $row->id);
                        if (! $token || $token->user_id !== $row->user_id) {
                            $request->delete();

                            continue;
                        }
                        $request->update([
                            'client_token_id' => $token->id,
                            'access_token' => Crypt::encryptString($row->access_token),
                        ]);
                    }
                }, 3);
            });
    }
}
