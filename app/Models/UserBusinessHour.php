<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserBusinessHour extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'user_id',
        'day_of_week',
        'interval_order',
        'starts_at',
        'ends_at',
        'is_unavailable',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'interval_order' => 'integer',
            'starts_at' => 'datetime:H:i',
            'ends_at' => 'datetime:H:i',
            'is_unavailable' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
