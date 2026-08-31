<?php

namespace App\Models;

use App\Support\BrazilianMoney;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EventCart extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CHECKOUT = 'checkout';

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = ['organization_id', 'event_id', 'conversation_id', 'department_id', 'contact_id', 'user_id', 'status', 'total_amount', 'expires_at', 'checkout_at', 'completed_at', 'canceled_at', 'metadata'];

    protected function casts(): array
    {
        return ['total_amount' => 'integer', 'expires_at' => 'datetime', 'checkout_at' => 'datetime', 'completed_at' => 'datetime', 'canceled_at' => 'datetime', 'metadata' => 'array'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(EventCartItem::class);
    }

    public function locks(): HasMany
    {
        return $this->hasMany(EventTableLock::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(ConversationPayment::class)->latestOfMany();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ConversationPayment::class);
    }

    public function formattedTotal(): string
    {
        return BrazilianMoney::format($this->total_amount);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
