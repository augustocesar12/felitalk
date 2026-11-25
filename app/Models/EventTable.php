<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTable extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'sector_id', 'number', 'sequence', 'capacity', 'price_override', 'is_active', 'is_blocked', 'x', 'y', 'width', 'height', 'rotation', 'shape', 'sold_payment_id', 'manual_sale_id', 'sold_at', 'metadata'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'capacity' => 'integer', 'price_override' => 'integer', 'is_active' => 'boolean', 'is_blocked' => 'boolean', 'x' => 'float', 'y' => 'float', 'width' => 'float', 'height' => 'float', 'rotation' => 'float', 'sold_at' => 'datetime', 'metadata' => 'array'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(EventSector::class, 'sector_id');
    }

    public function soldPayment(): BelongsTo
    {
        return $this->belongsTo(ConversationPayment::class, 'sold_payment_id');
    }

    public function manualSale(): BelongsTo
    {
        return $this->belongsTo(EventManualSale::class, 'manual_sale_id');
    }

    public function locks(): HasMany
    {
        return $this->hasMany(EventTableLock::class);
    }

    public function cartItems(): BelongsToMany
    {
        return $this->belongsToMany(EventCartItem::class, 'event_cart_item_table')->withTimestamps();
    }

    public function price(): int
    {
        return (int) ($this->price_override ?? $this->sector?->price ?? 0);
    }
}
