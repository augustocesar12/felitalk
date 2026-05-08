<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AttendantWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $setupUrl,
    ) {
    }

    public function build(): static
    {
        return $this
            ->subject('Seus acessos ao portal de atendimento')
            ->view('emails.attendant-welcome');
    }
}
