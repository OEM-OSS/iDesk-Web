<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A session iDesk Server's relay (hbbr) carried, as it reported it
 * (issue #130). conn_type is already the console's session type.
 */
#[Fillable(['uuid', 'rustdesk_id', 'conn_type', 'controller_ip', 'device_ip', 'started_at', 'ended_at', 'bytes', 'relay_node_id', 'relay_node_name'])]
class RelaySession extends Model
{
    public function relayNode(): BelongsTo
    {
        return $this->belongsTo(RelayNode::class)->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'conn_type' => 'integer',
            'relay_node_id' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'bytes' => 'integer',
        ];
    }
}
