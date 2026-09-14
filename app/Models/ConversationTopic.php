<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationTopic extends Model
{
    public const SOURCES = ['manual', 'rule', 'ai', 'legacy'];

    protected $fillable = [
        'organization_id', 'conversation_id', 'context_id', 'name', 'source',
        'confidence', 'started_at', 'ended_at', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:4', 'started_at' => 'datetime',
            'ended_at' => 'datetime', 'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function context(): BelongsTo
    {
        return $this->belongsTo(ConversationContext::class, 'context_id');
    }
}
