<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmbeddedSession extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['context' => 'array', 'expires_at' => 'datetime', 'exchange_expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }

    public function identity()
    {
        return $this->belongsTo(IntegrationIdentity::class, 'integration_identity_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}
