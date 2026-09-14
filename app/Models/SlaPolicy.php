<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SlaPolicy extends Model
{
    protected $fillable = [
        'organization_id', 'department_id', 'priority', 'first_response_minutes',
        'resolution_minutes', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'first_response_minutes' => 'integer', 'resolution_minutes' => 'integer', 'is_active' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
