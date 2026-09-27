<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationStorageUsage extends Model
{
    protected $fillable = [
        'organization_id',
        'storage_uuid',
        'used_bytes',
        'reserved_bytes',
        'reconciled_at',
    ];

    protected function casts(): array
    {
        return [
            'used_bytes' => 'integer',
            'reserved_bytes' => 'integer',
            'reconciled_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
