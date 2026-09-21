<?php

namespace App\Mail;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TenantActivatedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Organization $organization, public User $administrator, public string $accessUrl) {}

    public function build(): static
    {
        return $this->subject('FeliTalk ativado para '.$this->organization->name)->view('emails.tenant-activated');
    }
}
