<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepartmentBusinessHour extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'department_id',
        'day_of_week',
        'interval_order',
        'opens_at',
        'closes_at',
        'is_closed',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'interval_order' => 'integer',
            'opens_at' => 'datetime:H:i',
            'closes_at' => 'datetime:H:i',
            'is_closed' => 'boolean',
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
