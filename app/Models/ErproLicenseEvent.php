<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErproLicenseEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'received_at' => 'datetime'];
    }
}
