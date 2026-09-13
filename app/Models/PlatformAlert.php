<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformAlert extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'resolved_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function webhook()
    {
        return $this->belongsTo(AutomationWebhook::class, 'automation_webhook_id');
    }
}
