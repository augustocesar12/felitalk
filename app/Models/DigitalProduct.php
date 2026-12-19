<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DigitalProduct extends Model
{
    protected $guarded = [];

    public function components()
    {
        return $this->belongsToMany(self::class, 'digital_bundle_components', 'bundle_id', 'component_id')
            ->withPivot('position')->orderByPivot('position');
    }

    public function isBundle(): bool
    {
        return $this->kind === 'bundle';
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'price_cents' => 'integer', 'size_bytes' => 'integer'];
    }
}
