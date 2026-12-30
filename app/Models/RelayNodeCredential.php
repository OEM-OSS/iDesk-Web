<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RelayNodeCredential extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'instance_uid', 'boot_id', 'reports_boot_id', 'registration_revision'];

    protected function casts(): array
    {
        return [
            'generation' => 'integer',
            'reports_boot_id' => 'boolean',
            'issued_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(RelayNode::class, 'relay_node_id');
    }
}
