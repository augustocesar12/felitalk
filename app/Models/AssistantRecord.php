<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantRecord extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'quantity' => 'integer', 'details' => 'array'];
    }
}
