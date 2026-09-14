<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactIdentity extends Model
{
    public const TYPES = ['whatsapp', 'phone', 'email', 'external'];

    protected $fillable = [
        'organization_id', 'contact_id', 'type', 'provider', 'provider_instance_id',
        'value', 'normalized_value', 'verified_at', 'metadata',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'metadata' => 'array'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
