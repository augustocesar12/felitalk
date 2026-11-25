<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventManualSale extends Model
{
    protected $fillable = [
        'organization_id', 'event_id', 'department_id', 'event_table_id', 'sold_by',
        'payment_method', 'payment_reference', 'amount', 'currency', 'buyer_name',
        'buyer_phone', 'notes', 'sold_at',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'sold_at' => 'datetime'];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(EventTable::class, 'event_table_id');
    }
}
