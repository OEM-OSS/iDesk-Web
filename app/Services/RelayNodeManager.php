<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\RelaySession;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RelayNodeManager
{
    public const TICKET_MODES = ['optional', 'required'];

    public function __construct(private RelayPool $pool) {}

    public static function ticketMode(): string
    {
        return Setting::get('relay_ticket_mode') === 'optional' ? 'optional' : 'required';
    }

    public static function fingerprint(): ?string
    {
        $key = Setting::server('public_key');
        $raw = base64_decode($key, true);

        return $raw !== false && strlen($raw) === 32 && trim($raw, "\0") !== '' && base64_encode($raw) === $key
            ? hash('sha256', $raw) : null;
    }

    public function configuration(RelayNode $node): array
    {
        abort_unless(self::fingerprint(), 503, 'Service public key unavailable.');

        return [
            'schema' => 1, 'node_uid' => $node->node_uid, 'name' => $node->name,
            'enabled' => $node->enabled && ! $node->draining, 'config_version' => $node->config_version,
            'public_key' => Setting::server('public_key'), 'relay_group' => $node->relay_group,
            'relay_ticket_mode' => self::ticketMode(),
            'advertise' => [
                'host' => $node->advertise_host, 'port' => $node->advertise_port,
                'ws_url' => $node->ws_url ?: null,
            ],
            'listen' => ['host' => $node->listen_host ?: null, 'port' => $node->listen_port],
            'limits' => RelayLimits::normalize($node->limits ?? []), 'poll_interval' => 15,
        ];
    }

    /** Called only with validated form values. Never copy identity or runtime fields. */
    private function fill(RelayNode $node, array $data): void
    {
        $node->fill(array_intersect_key($data, array_flip([
            'name', 'region', 'relay_group', 'sort_order', 'note', 'advertise_host', 'advertise_port',
            'probe_host', 'probe_port', 'listen_host', 'listen_port', 'ws_url', 'native_enabled',
            'native_ws_enabled', 'limits',
            'capacity_mbps', 'capacity_pairs', 'warn_pct', 'recover_pct', 'wss_probe_enabled',
        ])));
        $node->advertise_host = RelayAddress::host($node->advertise_host);
        $node->advertise_port ??= 21117;
        $node->probe_host = $node->probe_host ? RelayAddress::host($node->probe_host) : null;
        $node->ws_url = trim((string) $node->ws_url) ?: null;
        if (! $node->ws_url) {
            $node->wss_probe_enabled = false;
        } else {
            $key = RelayNodeValidation::wssKey($node->ws_url);
            if ($key === null) {
                throw ValidationException::withMessages(['form.ws_url' => __('relays.invalid_wss')]);
            }
            if (RelayNodeValidation::wssTaken($key, $node)) {
                throw ValidationException::withMessages(['form.ws_url' => __('relays.duplicate_wss')]);
            }
        }
        validator([
            'capacity_mbps' => $node->capacity_mbps, 'capacity_pairs' => $node->capacity_pairs,
            'warn_pct' => $node->warn_pct ?? 80, 'recover_pct' => $node->recover_pct ?? 70,
        ], [
            'capacity_mbps' => 'nullable|integer|min:1|max:2147483647',
            'capacity_pairs' => 'nullable|integer|min:1|max:2147483647',
            'warn_pct' => 'integer|min:2|max:100', 'recover_pct' => 'integer|min:1|lt:warn_pct',
        ])->validate();
        $node->listen_host = $node->listen_host ?: null;
        if ($node->native_ws_enabled && RelayNodeValidation::conflictsWithId($node->advertise_port)) {
            throw ValidationException::withMessages(['advertise_port' => __('relays.id_conflict')]);
        }
        if (RelayNode::where('address_key', hash('sha256', $node->endpoint()))
            ->when($node->exists, fn ($q) => $q->whereKeyNot($node->id))->exists()) {
            throw ValidationException::withMessages(['advertise_host' => __('relays.duplicate')]);
        }
        $domain = $node->native_ws_enabled ? RelayNodeValidation::nativeWsDomain($node->advertise_host) : null;
        if ($domain !== null && RelayNode::where('native_ws_enabled', true)
            ->when($node->exists, fn ($q) => $q->whereKeyNot($node->id))
            ->pluck('advertise_host')->contains(fn ($host) => RelayNodeValidation::nativeWsDomain($host) === $domain)) {
            throw ValidationException::withMessages(['form.advertise_host' => __('relays.duplicate_native_ws')]);
        }
    }

    public function create(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $node = $this->insert($data, 'managed');

            return [$node, $this->issue($node)];
        });
    }

    public function createLegacy(array $data): RelayNode
    {
        return DB::transaction(function () use ($data) {
            $node = $this->insert($data, 'legacy');
            $this->pool->bump();

            return $node;
        });
    }

    private function insert(array $data, string $kind): RelayNode
    {
        if (! $this->pool->lock() || RelayNode::count() >= RelayPool::MAX_NODES) {
            throw ValidationException::withMessages(['pool' => __('relays.full')]);
        }
        $node = new RelayNode(['kind' => $kind]);
        $this->fill($node, $data);
        $node->save();

        return $node->refresh();
    }

    private function locked(RelayNode $node): RelayNode
    {
        $this->pool->lock();

        return RelayNode::lockForUpdate()->findOrFail($node->id);
    }

    public function update(RelayNode $node, array $data): void
    {
        DB::transaction(function () use ($node, $data) {
            $row = $this->locked($node);
            if ($row->kind === 'embedded') {
                unset($data['listen_host'], $data['listen_port'], $data['probe_host'], $data['probe_port']);
            }
            $this->fill($row, $data);
            if ($row->isDirty(['advertise_host', 'advertise_port'])) {
                $row->address_source = 'manual';
            }
            if (! $row->ws_url && Setting::get(RelayPool::WEB) === $row->node_uid) {
                Setting::put(RelayPool::WEB, null);
            }
            $routing = $row->isDirty(['advertise_host', 'advertise_port', 'probe_host', 'probe_port',
                'native_enabled', 'native_ws_enabled', 'sort_order', 'relay_group', 'ws_url']);
            if ($row->isDirty(['name', 'limits', 'advertise_host', 'advertise_port', 'listen_host',
                'listen_port', 'relay_group', 'ws_url'])) {
                $row->config_version++;
            }
            $row->save();
            if ($routing) {
                $this->pool->bump();
            }
        });
    }

    public function enable(RelayNode $node, bool $enabled): void
    {
        $this->admission($node, 'enabled', $enabled);
    }

    public function drain(RelayNode $node, bool $draining): void
    {
        $this->admission($node, 'draining', $draining);
    }

    private function admission(RelayNode $node, string $field, bool $value): void
    {
        DB::transaction(function () use ($node, $field, $value) {
            $row = $this->locked($node);
            if ($row->{$field} !== $value) {
                $row->{$field} = $value;
                $row->config_version++;
                // A resumed node must acknowledge the enable before first use.
                $row->applied_version = null;
                $row->save();
                $this->pool->bump();
            }
        });
    }

    /** Exchange a newly generated secret for its digest in the same transaction as unbinding. */
    public function issue(RelayNode $node): string
    {
        return DB::transaction(function () use ($node) {
            $row = $this->locked($node);
            $token = 'idn_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $credential = $row->credential()->firstOrNew([]);
            $credential->fill([
                'token_hash' => hash('sha256', $token), 'token_prefix' => substr($token, 0, 12),
                'generation' => (int) $credential->generation + 1, 'issued_at' => now(),
                'instance_uid' => null, 'boot_id' => null, 'registration_revision' => null,
                'last_used_at' => null, 'revoked_at' => null,
            ]);
            $row->credential()->save($credential);
            // The previous generation can no longer authenticate its final reports.
            RelaySession::where('relay_node_id', $row->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            if ($row->kind === 'legacy') {
                $row->kind = 'managed';
            }
            $row->fill(RelayNode::RESET)->save();
            $this->pool->bump();
            $node->refresh();

            return $token;
        });
    }

    public function revoke(RelayNode $node): void
    {
        DB::transaction(function () use ($node) {
            $row = $this->locked($node);
            abort_unless($row->kind === 'managed', 422);
            $row->credential()->update(['revoked_at' => now(), 'boot_id' => null, 'instance_uid' => null]);
            RelaySession::where('relay_node_id', $row->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $row->fill(RelayNode::RESET)->save();
            $this->pool->bump();
        });
    }

    public function delete(RelayNode $node): void
    {
        DB::transaction(function () use ($node) {
            $row = $this->locked($node);
            abort_if($row->kind === 'embedded', 422);
            $row->credential()->delete();
            RelaySession::where('relay_node_id', $row->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            if (Setting::get(RelayPool::WEB) === $row->node_uid) {
                Setting::put(RelayPool::WEB, null);
            }
            $row->delete();
            RelayNode::onlyTrashed()->whereKey($row->id)->update(['address_key' => null]);
            $this->pool->bump();
        });
    }

    public function setWeb(?RelayNode $node): void
    {
        DB::transaction(function () use ($node) {
            $this->pool->lock();
            if ($node) {
                $node = $this->locked($node);
                if (! $node->enabled || $node->draining || RelayNodeValidation::wssKey((string) $node->ws_url) === null) {
                    throw ValidationException::withMessages(['ws_url' => __('relays.select_web_error')]);
                }
            }
            Setting::put(RelayPool::WEB, $node?->node_uid);
            $this->pool->bump();
        });
    }
}
