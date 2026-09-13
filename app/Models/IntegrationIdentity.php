<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationIdentity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function application()
    {
        return $this->belongsTo(IntegrationApplication::class, 'integration_application_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
