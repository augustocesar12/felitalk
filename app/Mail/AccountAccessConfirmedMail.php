<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AccountAccessConfirmedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $accessUrl) {}

    public function build(): static
    {
        return $this->subject('Senha definida e acesso ao FeliTalk confirmado')
            ->view('emails.account-access-confirmed');
    }
}
