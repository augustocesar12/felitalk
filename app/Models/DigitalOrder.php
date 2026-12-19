<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DigitalOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['total_cents' => 'integer', 'paid_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DigitalOrderItem::class);
    }
}
