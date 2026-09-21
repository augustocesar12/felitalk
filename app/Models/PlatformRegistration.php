<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformRegistration extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['client_secret', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted', 'webhook_secret' => 'encrypted', 'metadata' => 'array',
            'registered_at' => 'datetime', 'last_sync_at' => 'datetime', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime',
        ];
    }
}
