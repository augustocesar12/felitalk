<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Meeting extends Model
{
    protected $fillable = [
        'organization_id', 'conversation_id', 'contact_id', 'created_by', 'provider',
        'remote_meeting_id', 'idempotency_key', 'status', 'host_url', 'guest_url', 'started_at',
        'ended_at', 'expires_at', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'ended_at' => 'datetime', 'expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }

    public function conversation(): BelongsTo { return $this->belongsTo(Conversation::class); }

    public function contact(): BelongsTo { return $this->belongsTo(Contact::class); }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
