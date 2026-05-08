<?php

namespace App\Mail;

use App\Models\WhatsappInstance;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BrevoTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly WhatsappInstance $instance,
    ) {
    }

    public function build(): static
    {
        return $this
            ->subject('Teste de email da instancia ' . $this->instance->name)
            ->view('emails.brevo-test');
    }
}
