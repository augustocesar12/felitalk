<?php

namespace App\Mail;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class DepartmentInternalConversationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public string $referenceCode;

    public function __construct(
        public readonly Department $department,
        public readonly Conversation $conversation,
        public readonly string $headline,
        public readonly string $summary,
        public readonly ?User $actor = null,
        public readonly ?string $reason = null,
        public readonly ?string $portalUrl = null,
    ) {
        $this->referenceCode = $conversation->internalReferenceCode();
        $this->subject($headline . ' · ' . $this->referenceCode);
    }

    public function build(): static
    {
        return $this->view('emails.department-internal-conversation');
    }
}
