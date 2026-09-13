<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FiscalDocument extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['provider_payload'];

    protected function casts(): array
    {
        return ['effective_date' => 'date', 'provider_payload' => 'array'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(ConversationPayment::class, 'conversation_payment_id');
    }
}
