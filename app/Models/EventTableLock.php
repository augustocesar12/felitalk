<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTableLock extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_RELEASED = 'released';

    public const STATUS_CONVERTED = 'converted';

    protected $fillable = ['organization_id', 'event_id', 'event_table_id', 'event_cart_id', 'event_cart_item_id', 'contact_id', 'conversation_id', 'department_id', 'status', 'locked_at', 'expires_at', 'released_at', 'release_reason'];

    protected function casts(): array
    {
        return ['locked_at' => 'datetime', 'expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(EventTable::class, 'event_table_id');
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(EventCart::class, 'event_cart_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(EventCartItem::class, 'event_cart_item_id');
    }
}
