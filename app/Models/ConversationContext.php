<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConversationContext extends Model
{
    public const SOURCES = ['manual', 'rule', 'ai', 'legacy'];

    protected $fillable = [
        'organization_id', 'conversation_id', 'type', 'status', 'source', 'metadata', 'started_at', 'ended_at',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(ConversationTopic::class, 'context_id');
    }
}
