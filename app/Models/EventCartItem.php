<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventCartItem extends Model
{
    protected $fillable = ['event_cart_id', 'sector_id', 'unit_amount', 'quantity', 'subtotal', 'status'];

    protected function casts(): array
    {
        return ['unit_amount' => 'integer', 'quantity' => 'integer', 'subtotal' => 'integer'];
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(EventCart::class, 'event_cart_id');
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(EventSector::class, 'sector_id');
    }

    public function tables(): BelongsToMany
    {
        return $this->belongsToMany(EventTable::class, 'event_cart_item_table')->withTimestamps()->orderBy('sequence');
    }

    public function locks(): HasMany
    {
        return $this->hasMany(EventTableLock::class);
    }
}
