<?php

namespace App\Models;

use App\Services\Storage\AttachmentDeletionService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ConversationMessage extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(fn (self $message) => app(AttachmentDeletionService::class)
            ->stageMessage($message));
        static::deleted(fn (self $message) => app(AttachmentDeletionService::class)
            ->dispatchPendingForOrganization((int) $message->organization_id));
    }

    protected $fillable = [
        'organization_id',
        'conversation_id',
        'department_id',
        'whatsapp_instance_id',
        'external_message_id',
        'idempotency_key',
        'deduplication_fingerprint',
        'reply_to_message_id',
        'reply_to_external_message_id',
        'direction',
        'sender_type',
        'outbound_source',
        'outbound_purpose',
        'outbound_priority',
        'sender_user_id',
        'contact_phone',
        'message_type',
        'body',
        'original_body',
        'media_url',
        'media_mime_type',
        'status',
        'governor_status',
        'governor_reason_code',
        'governor_policy_version',
        'governed_at',
        'send_attempts',
        'last_send_attempt_at',
        'payload',
        'sent_at',
        'received_at',
        'delivered_at',
        'read_at',
        'edited_at',
        'edited_by',
        'deleted_at',
        'deleted_by',
        'ai_processed',
        'ai_intent',
        'ai_sentiment',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
            'governed_at' => 'datetime',
            'send_attempts' => 'integer',
            'last_send_attempt_at' => 'datetime',
            'ai_processed' => 'boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            'pending' => 'Pendente',
            'sending' => 'Enviando',
            'sent' => 'Enviada',
            'read' => 'Lida',
            'failed' => 'Falhou',
            'sent_simulated' => 'Enviada em simulacao',
            'suppressed' => 'Mensagem não enviada pelo controle de automação',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status ?? ''] ?? ucfirst((string) $status);
    }

    public function displayStatusLabel(): string
    {
        if ($this->status === 'suppressed') {
            return match ($this->governor_reason_code) {
                'duplicate_within_window' => 'Não enviada: mensagem repetida',
                'human_precedence' => 'Não enviada: atendimento humano ativo',
                'conversation_closed' => 'Não enviada: conversa encerrada',
                'cooldown_active' => 'Não enviada: intervalo entre mensagens',
                'anti_loop_detected', 'anti_loop_paused' => 'Não enviada: automação pausada por possível loop',
                default => 'Mensagem não enviada pelo controle de automação',
            };
        }
        if ($this->payload['delivery_uncertain'] ?? false) {
            return 'Envio aguardando verificacao';
        }
        if (($this->payload['source'] ?? null) === 'internal_portal' && $this->status === 'sent_simulated') {
            return 'Enviada internamente';
        }

        return self::statusLabel($this->status);
    }

    public function mediaCaptureStatus(): ?string
    {
        $status = $this->payload['media_capture']['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    public function internalMediaStatus(): ?string
    {
        $status = $this->payload['internal_media']['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            'text' => 'Texto',
            'image' => 'Imagem',
            'audio' => 'Audio',
            'video' => 'Video',
            'document' => 'Documento',
            'contact' => 'Contato',
            'unknown' => 'Nao definido',
        ];
    }

    public static function typeLabel(?string $type): string
    {
        return self::typeOptions()[$type ?? ''] ?? ucfirst((string) $type);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function whatsappInstance(): BelongsTo
    {
        return $this->belongsTo(WhatsappInstance::class);
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function replyToMessage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }

    public function editedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ConversationAttachment::class, 'conversation_message_id');
    }

    public function canBeEditedFromPanel(): bool
    {
        return $this->direction === 'outbound'
            && $this->sender_type === 'attendant'
            && in_array($this->status, config('event_engine.enabled') ? ['failed'] : ['pending', 'failed'], true)
            && $this->deleted_at === null;
    }

    public function canBeDeletedFromPanel(): bool
    {
        return $this->canBeEditedFromPanel();
    }

    public function isDeletedFromPanel(): bool
    {
        return $this->deleted_at !== null;
    }

    public function displayBody(): string
    {
        if ($this->isDeletedFromPanel()) {
            return 'Mensagem removida pelo painel.';
        }

        $attachmentLabel = $this->attachments->first()?->display_name;

        return $this->body
            ?: ($attachmentLabel
                ? '['.self::typeLabel($this->message_type).'] '.$attachmentLabel
                : '['.self::typeLabel($this->message_type).']');
    }

    /** @return array{message_id:?int,label:string,body:string}|null */
    public function replyPreview(): ?array
    {
        $snapshot = is_array($this->payload['reply_context'] ?? null)
            ? $this->payload['reply_context']
            : [];
        $quoted = $this->replyToMessage;

        if (! $quoted && ! $this->reply_to_external_message_id && $snapshot === []) {
            return null;
        }

        $label = $quoted
            ? ($quoted->direction === 'inbound'
                ? ($quoted->conversation?->contact?->name ?: 'Cliente')
                : ($quoted->senderUser?->name ?: 'Atendente'))
            : (string) ($snapshot['label'] ?? 'Mensagem citada');
        $body = $quoted?->displayBody() ?: (string) ($snapshot['body'] ?? '[Mensagem não disponível]');

        return [
            'message_id' => $quoted?->id ?? ($snapshot['message_id'] ?? null),
            'label' => $label,
            'body' => Str::limit($body, 240),
        ];
    }

    public function displayEditLabel(): ?string
    {
        if ($this->isDeletedFromPanel()) {
            return null;
        }

        if (! $this->edited_at) {
            return null;
        }

        return 'Editada '.Str::lower($this->edited_at->format('d/m/Y H:i'));
    }
}
