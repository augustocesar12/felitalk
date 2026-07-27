<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationAttachmentTranscription extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'organization_id',
        'conversation_id',
        'conversation_message_id',
        'conversation_attachment_id',
        'provider',
        'model',
        'status',
        'transcript',
        'searchable_text',
        'language',
        'segments',
        'duration_seconds',
        'error_message',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'estimated_cost_usd',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'segments' => 'array',
            'duration_seconds' => 'decimal:2',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'estimated_cost_usd' => 'decimal:6',
            'processed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ConversationMessage::class, 'conversation_message_id');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(ConversationAttachment::class, 'conversation_attachment_id');
    }
}
