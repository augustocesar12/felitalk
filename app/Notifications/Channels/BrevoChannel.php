<?php

namespace App\Notifications\Channels;

use App\Services\Mail\PlatformBrevoMailService;
use Illuminate\Notifications\Notification;
use LogicException;

class BrevoChannel
{
    public function __construct(
        private readonly PlatformBrevoMailService $mailService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function send(object $notifiable, Notification $notification): array
    {
        if (! method_exists($notification, 'toBrevo')) {
            throw new LogicException('A notificacao precisa implementar o metodo toBrevo.');
        }

        $message = $notification->toBrevo($notifiable);

        return $this->mailService->send(
            toEmail: (string) $notifiable->getEmailForVerification(),
            toName: (string) $notifiable->name,
            subject: (string) $message['subject'],
            htmlContent: (string) $message['html'],
            textContent: $message['text'] ?? null,
        );
    }
}
