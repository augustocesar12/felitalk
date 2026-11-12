<?php

namespace App\Models;

use App\Domain\Conversations\ConversationStatus;
use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Services\Storage\AttachmentDeletionService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Conversation extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::deleting(function (self $conversation): void {
            if ($conversation->isForceDeleting()) {
                app(AttachmentDeletionService::class)->stageConversation($conversation);
            }
        });
        static::deleted(function (self $conversation): void {
            if ($conversation->isForceDeleting()) {
                app(AttachmentDeletionService::class)
                    ->dispatchPendingForOrganization((int) $conversation->organization_id);
            }
        });
    }

    protected $fillable = [
        'organization_id',
        'whatsapp_instance_id',
        'contact_id',
        'customer_company_id',
        'requester_user_id',
        'current_department_id',
        'assigned_user_id',
        'status',
        'canonical_status',
        'priority',
        'subject',
        'origin',
        'last_message',
        'last_message_at',
        'unread_count',
        'assigned_at',
        'closed_by',
        'deleted_by',
        'closed_at',
        'first_response_at',
        'first_response_due_at',
        'resolution_due_at',
        'first_responded_at',
        'resolved_at',
        'breached_at',
        'ai_summary',
        'ai_suggested_department_id',
        'ai_intent',
        'ai_sentiment',
        'requires_human',
        'bot_enabled',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'assigned_at' => 'datetime',
            'closed_at' => 'datetime',
            'first_response_at' => 'datetime',
            'first_response_due_at' => 'datetime',
            'resolution_due_at' => 'datetime',
            'first_responded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'breached_at' => 'datetime',
            'requires_human' => 'boolean',
            'bot_enabled' => 'boolean',
            'metadata' => 'array',
            'unread_count' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            'waiting' => 'Aguardando',
            'open' => 'Em atendimento',
            'analysis' => 'Em analise',
            'paused' => 'Pausado',
            'resolved' => 'Finalizado',
            'canceled' => 'Cancelado',
            'closed' => 'Encerrado',
            'pending_contact' => 'Aguardando contato',
            'pending_agent' => 'Aguardando atendente',
            'transferred' => 'Transferido',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status ?? ''] ?? ucfirst((string) $status);
    }

    public function canonicalStatus(): ConversationStatus
    {
        return ConversationStatus::tryFrom((string) $this->canonical_status)
            ?? app(LegacyConversationStatusMapper::class)->toCanonical($this->status);
    }

    /**
     * @return array<string, string>
     */
    public static function priorityOptions(): array
    {
        return [
            'low' => 'Baixa',
            'normal' => 'Normal',
            'high' => 'Alta',
            'urgent' => 'Urgente',
        ];
    }

    public static function priorityLabel(?string $priority): string
    {
        return self::priorityOptions()[$priority ?? ''] ?? ucfirst((string) $priority);
    }

    public function isInternalPortal(): bool
    {
        return $this->origin === 'internal_portal';
    }

    public function follows(): HasMany
    {
        return $this->hasMany(ConversationFollow::class);
    }

    public function internalRequestType(): string
    {
        return (string) ($this->metadata['internal_request_type'] ?? 'request');
    }

    public function isTicket(): bool
    {
        return $this->internalRequestType() === 'ticket';
    }

    /**
     * @return array<string, string>
     */
    public static function ticketStatusOptions(): array
    {
        return [
            'waiting' => 'Aberto',
            'analysis' => 'Em analise',
            'open' => 'Em atendimento',
            'paused' => 'Pausado',
            'resolved' => 'Finalizado',
            'canceled' => 'Cancelado',
            'closed' => 'Encerrado',
        ];
    }

    public static function ticketStatusLabel(?string $status): string
    {
        return self::ticketStatusOptions()[$status ?? ''] ?? self::statusLabel($status);
    }

    public function internalReferenceCode(): string
    {
        $prefix = $this->internalRequestType() === 'ticket' ? 'CHM' : 'SOL';

        return sprintf('%s-%06d', $prefix, (int) $this->id);
    }

    public function requesterDisplayName(): string
    {
        return (string) ($this->requesterUser?->name
            ?? $this->metadata['requester_name']
            ?? 'Solicitante interno');
    }

    public function ticketCustomerName(): string
    {
        return (string) ($this->contact?->name
            ?? $this->metadata['ticket_customer_name']
            ?? $this->requesterDisplayName());
    }

    public function ticketCustomerPhone(): ?string
    {
        $phone = trim((string) ($this->contact?->phone ?? $this->metadata['ticket_customer_phone'] ?? ''));

        return $phone !== '' ? $phone : null;
    }

    public function ticketCustomerEmail(): ?string
    {
        $email = trim((string) ($this->contact?->email ?? $this->metadata['ticket_customer_email'] ?? ''));

        return $email !== '' ? $email : null;
    }

    public function ticketRoom(): ?string
    {
        $room = trim((string) ($this->metadata['internal_ticket_room'] ?? ''));

        return $room !== '' ? $room : null;
    }

    public function ticketEnvironment(): ?string
    {
        $environment = trim((string) ($this->metadata['internal_ticket_environment'] ?? ''));

        if ($environment !== '') {
            return $environment;
        }

        $legacyLocation = trim((string) ($this->metadata['internal_ticket_location'] ?? ''));

        return $legacyLocation !== '' ? $legacyLocation : null;
    }

    public function ticketLocationLabel(): string
    {
        $parts = array_filter([
            $this->ticketEnvironment(),
            $this->ticketRoom(),
        ]);

        if ($parts !== []) {
            return implode(' / ', $parts);
        }

        return 'Nao informado';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function whatsappInstance(): BelongsTo
    {
        return $this->belongsTo(WhatsappInstance::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function customerCompany(): BelongsTo
    {
        return $this->belongsTo(CustomerCompany::class);
    }

    public function requesterUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function currentDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'current_department_id');
    }

    public function aiSuggestedDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'ai_suggested_department_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(Meeting::class);
    }

    public function contexts(): HasMany
    {
        return $this->hasMany(ConversationContext::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(ConversationTopic::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ConversationAssignment::class)->orderBy('assigned_at');
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ConversationAttachment::class);
    }

    public function apiUsageLogs(): HasMany
    {
        return $this->hasMany(ApiUsageLog::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ConversationPayment::class)->latest('id');
    }

    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
    }

    public function channelPhoneNumber(): ?string
    {
        $this->loadMissing('whatsappInstance');

        return PhoneNumber::normalize(
            $this->whatsappInstance?->phone_number
            ?? $this->metadata['channel_phone_number']
            ?? null
        );
    }

    public function usesSameChannelAs(?WhatsappInstance $instance): bool
    {
        if (! $instance) {
            return $this->whatsapp_instance_id === null;
        }

        $conversationChannelPhone = $this->channelPhoneNumber();
        $instanceChannelPhone = PhoneNumber::normalize($instance->phone_number);

        if ($conversationChannelPhone && $instanceChannelPhone) {
            return $conversationChannelPhone === $instanceChannelPhone;
        }

        return (int) $this->whatsapp_instance_id === (int) $instance->id;
    }

    public function sharesChannelWith(self $other): bool
    {
        $thisPhone = $this->channelPhoneNumber();
        $otherPhone = $other->channelPhoneNumber();

        if ($thisPhone && $otherPhone) {
            return $thisPhone === $otherPhone;
        }

        return $this->whatsapp_instance_id !== null
            && $other->whatsapp_instance_id !== null
            && (int) $this->whatsapp_instance_id === (int) $other->whatsapp_instance_id;
    }

    public function syncWhatsappChannel(?WhatsappInstance $instance): bool
    {
        $metadata = $this->metadata ?? [];
        $channelPhoneNumber = PhoneNumber::normalize($instance?->phone_number);

        if ($channelPhoneNumber !== null) {
            $metadata['channel_phone_number'] = $channelPhoneNumber;
        } else {
            unset($metadata['channel_phone_number']);
        }

        if ($instance?->provider) {
            $metadata['channel_provider'] = $instance->provider;
        } else {
            unset($metadata['channel_provider']);
        }

        $attributes = [
            'whatsapp_instance_id' => $instance?->id,
            'metadata' => $metadata,
        ];

        $dirty = (int) $this->whatsapp_instance_id !== (int) ($instance?->id)
            || ($this->metadata ?? []) !== $metadata;

        if ($dirty) {
            $this->forceFill($attributes)->save();
        }

        return $dirty;
    }
}
