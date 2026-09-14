<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditTrail extends Model
{
    protected $fillable = [
        'organization_id', 'actor_id', 'action', 'entity_type', 'entity_id', 'before',
        'after', 'source', 'correlation_id', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['entity_id' => 'integer', 'before' => 'array', 'after' => 'array', 'occurred_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
