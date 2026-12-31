<?php

use App\Models\ClientToken;
use App\Models\Device;
use App\Models\OidcAuthRequest;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('upgrades legacy sessions in batches and rolls the schema back without recovering plaintext', function () {
    // MySQL DDL commits implicitly. Keep the suite transaction on its own
    // connection, just as the account book upgrade tests do.
    $original = DB::getDefaultConnection();
    $config = config("database.connections.$original");
    $name = 'client_token_upgrade';
    $prefix = $original === 'sqlite' ? '' : 'ct_'.bin2hex(random_bytes(4)).'_';
    $config['prefix'] = $prefix;
    $config['prefix_indexes'] = true;
    config(["database.connections.$name" => $config]);
    DB::setDefaultConnection($name);
    Schema::clearResolvedInstance('db.schema');
    $tables = [];

    try {
        $connection = DB::connection($name);
        $schema = $connection->getSchemaBuilder();
        expect($connection->getPdo())->not->toBe(DB::connection($original)->getPdo())
            ->and($connection->getTablePrefix())->toBe($prefix)
            ->and(Schema::hasTable('users'))->toBeFalse();

        $tables = ['oidc_auth_requests', 'client_tokens', 'devices', 'device_groups', 'user_groups', 'users'];
        Schema::create('users', fn (Blueprint $table) => $table->id());
        DB::table('users')->insert(['id' => 1]);
        (require database_path('migrations/2026_07_21_000001_create_core_domain_tables.php'))->up();
        (require database_path('migrations/2026_07_24_000007_create_oidc_auth_requests_table.php'))->up();
        $migration = require database_path('migrations/2027_01_01_000001_protect_client_tokens.php');

        $rows = [];
        for ($i = 0; $i < 205; $i++) {
            $rows[] = ['user_id' => 1, 'token' => Str::random(48)];
        }
        DB::table('client_tokens')->insert($rows);
        DB::table('client_tokens')->where('token', $rows[1]['token'])->update(['expires_at' => now()->subDay()]);
        $plain = $rows[204]['token'];
        $pending = OidcAuthRequest::start([]);
        $pending->forceFill(['authorized_at' => now(), 'user_id' => 1, 'access_token' => $plain])->save();
        $orphan = OidcAuthRequest::start([]);
        $orphan->forceFill(['authorized_at' => now(), 'user_id' => 1, 'access_token' => Str::random(48)])->save();

        $migration->up();
        $migration->up();
        $issued = ClientToken::findValid($plain);
        $pending->refresh();
        expect(Schema::hasIndex('client_tokens', ['token_hash'], 'unique'))->toBeTrue()
            ->and(Schema::hasIndex('client_tokens', ['token'], 'unique'))->toBeTrue()
            ->and(DB::table('client_tokens')->whereNotNull('token')->count())->toBe(0)
            ->and(ClientToken::whereNotNull('token_hash')->count())->toBe(205)
            ->and(ClientToken::findValid($rows[0]['token']))->not->toBeNull()
            ->and(ClientToken::findValid($rows[1]['token']))->toBeNull()
            ->and($issued->token_hash)->toBe(hash('sha256', $plain))
            ->and($pending->client_token_id)->toBe($issued->id)
            ->and(Crypt::decryptString($pending->access_token))->toBe($plain)
            ->and($orphan->fresh())->toBeNull();
        $issued->delete();
        expect($pending->fresh()->client_token_id)->toBeNull();

        $migration->down();
        expect(Schema::hasColumn('client_tokens', 'token_hash'))->toBeFalse()
            ->and(Schema::hasColumn('oidc_auth_requests', 'client_token_id'))->toBeFalse()
            ->and(ClientToken::count())->toBe(0)
            ->and(OidcAuthRequest::count())->toBe(0);
        DB::table('client_tokens')->insert($rows[0]);
        $migration->up();
        expect(ClientToken::findValid($rows[0]['token']))->not->toBeNull();
    } finally {
        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        try {
            foreach ($tables as $table) {
                $schema->dropIfExists($table);
            }
        } finally {
            DB::purge($name);
        }
    }
});

it('preserves a device-bound bearer across an image rollback and revokes it on logout', function () {
    $user = User::factory()->create();
    $plain = Str::random(48);
    Device::create(['rustdesk_id' => '123456789', 'uuid' => 'mobile']);
    DB::table('client_tokens')->insert([
        'user_id' => $user->id, 'token' => $plain, 'device_id' => '123456789',
        'device_uuid' => 'mobile', 'expires_at' => now()->addDay(),
    ]);
    [, $other] = ClientToken::issue($user);
    $this->artisan('idesk:rehash-client-tokens')->assertSuccessful();
    $this->artisan('idesk:rehash-client-tokens')->assertSuccessful();
    expect(ClientToken::whereNotNull('token')->exists())->toBeFalse()
        ->and(ClientToken::findValid($plain)?->device_id)->toBe('123456789');
    $this->withToken($plain)->postJson('/api/currentUser')->assertOk();
    Auth::forgetGuards();
    $this->withToken($plain)->postJson('/api/logout')->assertOk();
    Auth::forgetGuards();
    $this->withToken($plain)->postJson('/api/currentUser')->assertUnauthorized();
    expect(ClientToken::findValid($other))->not->toBeNull();
});
