<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationApplication extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return ['allowed_origins' => 'array', 'permissions' => 'array', 'allowed_ips' => 'array', 'is_active' => 'boolean',
            'expires_at' => 'datetime', 'secret_rotated_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function identities()
    {
        return $this->hasMany(IntegrationIdentity::class);
    }
}
