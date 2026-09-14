<?php

namespace App\Services\Messaging;

use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;

final readonly class MediaReference
{
    public function __construct(
        public ?string $providerMediaId = null,
        public ?string $url = null,
        public ?string $mimeType = null,
        public ?string $fileName = null,
        public ?int $size = null,
        public ?ConversationAttachment $attachment = null,
        public ?ConversationMessage $inboundMessage = null,
        public ?WhatsappInstance $instance = null,
        public array $metadata = [],
    ) {}

    public static function fromAttachment(ConversationAttachment $attachment): self
    {
        return new self(
            mimeType: $attachment->mime_type,
            fileName: $attachment->display_name,
            size: $attachment->file_size,
            attachment: $attachment,
        );
    }
}
