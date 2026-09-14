<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationChange extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'provider_received_at' => 'datetime',
            'webhook_received_at' => 'datetime',
            'message_persisted_at' => 'datetime',
            'job_started_at' => 'datetime',
            'broadcast_dispatched_at' => 'datetime',
            'client_received_at' => 'datetime',
            'ui_rendered_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
