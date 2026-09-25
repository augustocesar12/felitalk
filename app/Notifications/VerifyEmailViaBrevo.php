<?php

namespace App\Notifications;

use App\Notifications\Channels\BrevoChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;

class VerifyEmailViaBrevo extends Notification
{
    use Queueable;

    /**
     * @return array<int, class-string>
     */
    public function via(object $notifiable): array
    {
        return [BrevoChannel::class];
    }

    /**
     * @return array{subject: string, html: string, text: string}
     */
    public function toBrevo(object $notifiable): array
    {
        $verificationPath = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) Config::get('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
            false,
        );
        $verificationUrl = rtrim((string) config('app.url'), '/').$verificationPath;

        return [
            'subject' => 'Confirme seu e-mail para ativar sua conta',
            'html' => view('emails.verify-email', [
                'user' => $notifiable,
                'verificationUrl' => $verificationUrl,
            ])->render(),
            'text' => "Confirme seu e-mail acessando: {$verificationUrl}",
        ];
    }
}
