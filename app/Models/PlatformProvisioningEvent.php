<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformProvisioningEvent extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['response' => 'array', 'processed_at' => 'datetime']; }
}
