<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventDelivery extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['available_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(DomainEvent::class, 'domain_event_id');
    }

    public function webhook()
    {
        return $this->belongsTo(AutomationWebhook::class, 'automation_webhook_id');
    }
}
