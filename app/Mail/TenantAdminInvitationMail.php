<?php

namespace App\Mail;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TenantAdminInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public Organization $organization, public string $setupUrl, public string $accessUrl) {}

    public function build(): static
    {
        return $this->subject('Seu acesso ao FeliTalk está pronto')->view('emails.tenant-admin-invitation');
    }
}
