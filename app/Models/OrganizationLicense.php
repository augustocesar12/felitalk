<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationLicense extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'snapshot' => 'array',
            'checked_at' => 'datetime',
            'last_check_attempt_at' => 'datetime',
            'last_validated_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    public function organization(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
