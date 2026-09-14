<?php

namespace App\Services\Messaging;

enum CanonicalMessageType: string
{
    case Text = 'text';
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case Document = 'document';
    case Location = 'location';
    case Contact = 'contact';
    case Interactive = 'interactive';
    case Reaction = 'reaction';
    case Unsupported = 'unsupported';

    public static function fromProvider(?string $type): self
    {
        return self::tryFrom(strtolower(trim((string) $type))) ?? self::Unsupported;
    }

    /**
     * The legacy persistence model used `unknown` and represented interactive
     * replies as text. Keep that mapping at the compatibility boundary only.
     */
    public function legacyValue(): string
    {
        return match ($this) {
            self::Unsupported => 'unknown',
            self::Interactive, self::Reaction => 'text',
            default => $this->value,
        };
    }
}
