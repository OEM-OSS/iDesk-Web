<?php

namespace App\Models;

use App\Services\RelayAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class RelayNode extends Model
{
    use SoftDeletes;

    protected $guarded = ['id', 'address_key', 'embedded_slot'];

    public const RESET = [
        'applied_version' => null, 'offered_version' => null, 'registered_at' => null, 'last_sync_at' => null,
        'server_version' => null, 'key_fingerprint' => null, 'last_error' => null,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'native_enabled' => 'boolean', 'native_ws_enabled' => 'boolean',
            'advertise_port' => 'integer', 'listen_port' => 'integer', 'probe_port' => 'integer',
            'config_version' => 'integer', 'applied_version' => 'integer', 'offered_version' => 'integer',
            'sort_order' => 'integer',
            'capacity_mbps' => 'integer', 'capacity_pairs' => 'integer',
            'warn_pct' => 'integer', 'recover_pct' => 'integer',
            'draining' => 'boolean', 'wss_probe_enabled' => 'boolean',
            'limits' => 'array', 'registered_at' => 'datetime', 'last_sync_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $node) {
            $node->node_uid = strtolower($node->node_uid ?? (string) Str::uuid());
            $node->advertise_host = RelayAddress::host($node->advertise_host);
            $node->advertise_port ??= 21117;
            $node->address_key = hash('sha256', $node->endpoint());
            $node->embedded_slot = $node->kind === 'embedded' ? 1 : null;
        });
    }

    public function endpoint(): string
    {
        return RelayAddress::format($this->advertise_host, $this->advertise_port);
    }

    public function credential(): HasOne
    {
        return $this->hasOne(RelayNodeCredential::class);
    }
}
