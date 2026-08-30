<?php

namespace App\Services\Events;

use App\Models\ConversationEvent;
use App\Models\EventCart;

class EventAuditService
{
    public function record(EventCart $cart, string $type, string $description, array $metadata = []): void
    {
        ConversationEvent::query()->create([
            'organization_id' => $cart->organization_id,
            'conversation_id' => $cart->conversation_id,
            'department_id' => $cart->department_id,
            'user_id' => $cart->user_id,
            'event_type' => $type,
            'description' => $description,
            'metadata' => array_merge(['event_id' => $cart->event_id, 'event_cart_id' => $cart->id], $metadata),
        ]);
    }
}
