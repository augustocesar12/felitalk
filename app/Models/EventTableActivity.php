<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTableActivity extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'organization_id', 'event_id', 'event_table_id', 'user_id', 'action',
        'before_state', 'after_state', 'manual_sale_id', 'created_at',
    ];

    protected function casts(): array
    {
        return ['before_state' => 'array', 'after_state' => 'array', 'created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
