<?php

namespace App\Models;

use App\Support\BrazilianMoney;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventSector extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'name', 'code', 'description', 'price', 'capacity_per_table', 'sequence', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'capacity_per_table' => 'integer', 'sequence' => 'integer', 'is_active' => 'boolean'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function tables(): HasMany
    {
        return $this->hasMany(EventTable::class, 'sector_id')->orderBy('sequence');
    }

    public function formattedPrice(): string
    {
        return BrazilianMoney::format($this->price);
    }
}
