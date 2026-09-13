<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationLicense extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'snapshot' => 'array', 'checked_at' => 'datetime', 'valid_until' => 'datetime'];
    }
}
