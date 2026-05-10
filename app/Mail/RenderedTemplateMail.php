<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class RenderedTemplateMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $templateSubject,
        public readonly string $templateHtml,
        public readonly ?string $brandName = null,
    ) {
    }

    public function build(): static
    {
        return $this
            ->subject($this->templateSubject)
            ->view('emails.rendered-template');
    }
}
