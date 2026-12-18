<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantMessage extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['body', 'media', 'historical_sender', 'historical_attachment_name'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'media' => 'encrypted:array', 'is_group' => 'boolean', 'mentions_bot' => 'boolean',
            'historical_at' => 'datetime', 'historical_sender' => 'encrypted', 'historical_attachment_name' => 'encrypted'];
    }
}
