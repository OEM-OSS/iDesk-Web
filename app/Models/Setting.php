<?php

namespace App\Models;

use App\Services\RelayPool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    /** Bound to the data volume, independent of restored console settings. */
    public const INSTALLATION_ID = 'idesk_installation_id';

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::query()->find($key)?->value ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        if (in_array($key, ['relay_servers', 'relay_server', 'relay_limits'], true)
            && app(RelayPool::class)->migrated()) {
            return;
        }
        if ($key === 'public_key' && app(RelayPool::class)->migrated()) {
            DB::transaction(function () use ($key, $value) {
                $pool = app(RelayPool::class);
                $pool->lock();
                $previous = static::server($key);
                static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
                if ($previous !== static::server($key)) {
                    $pool->bump();
                }
            });

            return;
        }
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);

        // Device memoizes the online window per process; without this flush a
        // long-lived process (schedule:work, queue workers, the test runner)
        // would keep judging presence by the OLD value after a settings save.
        if ($key === 'online_window') {
            Device::flushOnlineWindowCache();
        }
    }

    /**
     * A server value (id_server, relay_server, public_key): the saved setting,
     * else the env-backed config. Every reader resolves it this way, the
     * Settings page included. The web client read config alone, so a key
     * pasted on Settings never reached it and, with IDESK_PUBLIC_KEY
     * unset, every session died with LICENSE_MISMATCH (#75).
     *
     * A blank saved value counts as unset. Saving Settings stores every field,
     * so an install saved with empty server fields before the image supplied
     * them would otherwise hand the web client an empty key.
     */
    public static function server(string $name): string
    {
        if ($name === 'relay_server' && app(RelayPool::class)->managed()) {
            return '';
        }
        // The bundled server's key is whatever its private key says: the
        // entrypoint derives it at boot (#137). A key saved on Settings
        // earlier must not override it.
        if ($name === 'public_key' && static::bundledServerKey() !== '') {
            return static::bundledServerKey();
        }

        $saved = trim((string) static::get($name));

        return $saved !== '' ? $saved : trim((string) config('idesk.'.$name));
    }

    /** The bundled server's public key, or '' when hbbs runs elsewhere. */
    public static function bundledServerKey(): string
    {
        return config('idesk.embedded_server') ? trim((string) config('idesk.public_key')) : '';
    }

    /**
     * The configured relay pool as an ordered list of ['address' => …, 'geo' => …].
     *
     * The rendezvous server (hbbs) picks the relay for each session, not the
     * console — see docs/relay-protocol.md. The bundled hbbs is given these rows
     * as its `relay-servers` list (AdvertisedRelays); an hbbs that runs elsewhere
     * has to be configured by hand. When no list is configured we fall back to
     * the single `relay_server` env/setting so existing single-relay deployments
     * keep working.
     *
     * @return array<int, array{address: string, geo: string}>
     */
    public static function relayServers(): array
    {
        if (app(RelayPool::class)->migrated()) {
            return RelayNode::where('enabled', true)->where('draining', false)->where('native_enabled', true)
                ->when(! config('idesk.embedded_hbbr'), fn ($q) => $q->where('kind', '!=', 'embedded'))
                ->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (RelayNode $node) => ['address' => $node->endpoint(), 'geo' => (string) $node->region])->all();
        }
        $raw = static::get('relay_servers');

        if ($raw) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                $rows = [];

                foreach ($decoded as $row) {
                    $address = trim((string) ($row['address'] ?? ''));

                    if ($address === '') {
                        continue;
                    }

                    $rows[] = [
                        'address' => $address,
                        'geo' => trim((string) ($row['geo'] ?? '')),
                    ];
                }

                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        $single = static::server('relay_server');

        return $single === '' ? [] : [['address' => $single, 'geo' => '']];
    }
}
