<?php

namespace App\Models;

use App\Services\Storage\AttachmentDeletionService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ConversationAttachment extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(fn (self $attachment) => app(AttachmentDeletionService::class)
            ->stageAttachment($attachment));
        static::deleted(fn (self $attachment) => app(AttachmentDeletionService::class)
            ->dispatchPendingForOrganization((int) $attachment->organization_id));
    }

    protected $fillable = [
        'organization_id',
        'conversation_id',
        'conversation_message_id',
        'department_id',
        'whatsapp_instance_id',
        'direction',
        'media_type',
        'mime_type',
        'file_size',
        'storage_disk',
        'storage_path',
        'stored_name',
        'display_name',
        'original_name',
        'metadata',
    ];

    protected $hidden = ['temporary_link_digest'];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'metadata' => 'array',
            'temporary_link_expires_at' => 'datetime',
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

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function whatsappInstance(): BelongsTo
    {
        return $this->belongsTo(WhatsappInstance::class);
    }

    public function ocrResult(): HasOne
    {
        return $this->hasOne(ConversationAttachmentOcrResult::class, 'conversation_attachment_id');
    }

    public function transcription(): HasOne
    {
        return $this->hasOne(ConversationAttachmentTranscription::class, 'conversation_attachment_id');
    }
}
