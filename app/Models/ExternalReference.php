<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalReference extends Model
{
    protected $fillable = [
        'organization_id', 'entity_type', 'entity_id', 'system', 'resource_type', 'external_id', 'metadata',
    ];

    protected function casts(): array
    {
        return ['entity_id' => 'integer', 'metadata' => 'array'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
