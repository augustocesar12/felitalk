<?php

namespace App\Services\AI;

use App\Models\Conversation;

final class AIPrivacyMinimizer
{
    public function conversationInput(Conversation $conversation): string
    {
        $conversation->loadMissing('messages');

        return $conversation->messages->where('sender_type', '!=', 'system')->take(-12)->map(function ($message) {
            $body = mb_substr(trim((string) $message->body), 0, 1000);
            $body = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/u', '[email omitido]', $body) ?? $body;
            $body = preg_replace('/(?<!\d)(?:\+?\d[\s().-]?){10,15}(?!\d)/u', '[telefone omitido]', $body) ?? $body;

            return ($message->direction === 'inbound' ? 'Cliente' : 'Atendente').': '.$body;
        })->filter(fn ($line) => ! str_ends_with($line, ': '))->implode("\n");
    }
}
