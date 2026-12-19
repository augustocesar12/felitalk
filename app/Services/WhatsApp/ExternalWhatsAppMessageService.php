<?php

namespace App\Services\WhatsApp;

use App\Jobs\CaptureInboundConversationAttachment;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use App\Services\Messaging\GovernorStatus;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\PendingAutomationCancellationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class ExternalWhatsAppMessageService
{
    public function __construct(
        private ConversationService $conversations,
        private MessageService $messages,
        private PendingAutomationCancellationService $pendingAutomation,
    ) {}

    public static function humanHandoffActive(?Conversation $conversation): bool
    {
        return $conversation && $conversation->requires_human && ! $conversation->bot_enabled
            && data_get($conversation->metadata, 'services_context.handoff') === true
            && data_get($conversation->metadata, 'services_context.handoff_reason') === 'whatsapp_external';
    }

    /**
     * Returns false while a matching FeliTalk send is still awaiting its provider ID.
     *
     * @param  array<string, mixed>  $data
     */
    public function sync(WhatsappInstance $instance, array $data): bool
    {
        $id = $data['external_message_id'] ?? null;
        $phone = (string) ($data['phone'] ?? '');
        if (! ($data['from_me'] ?? false) || ($data['is_group'] ?? false)
            || ($data['is_channel'] ?? false) || ($data['is_broadcast'] ?? false)
            || ! is_string($id) || $id === '' || strlen($id) > 255
            || ! preg_match('/^\d{8,15}$/D', $phone)) {
            return true;
        }

        $message = null;
        $resolved = DB::transaction(function () use ($instance, $data, $id, $phone, &$message) {
            // Serialize linked-device events with other events for this instance.
            WhatsappInstance::where('organization_id', $instance->organization_id)
                ->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            if ($this->messages->isDuplicate((int) $instance->organization_id, $id, (int) $instance->id)) {
                return true;
            }

            // A panel send is persisted before calling the provider. Its echo can
            // arrive before the HTTP response supplies the external message ID.
            $possibleEcho = ConversationMessage::where('organization_id', $instance->organization_id)
                ->where('whatsapp_instance_id', $instance->id)
                ->where('direction', 'outbound')->where('contact_phone', $phone)
                ->whereNull('external_message_id')
                ->whereIn('status', ['pending', 'sending', 'sent'])
                ->where('created_at', '>=', now()->subMinutes(5))
                ->where('message_type', $data['message_type'] ?? 'text')
                ->where('body', $data['body'] ?? null)
                ->exists();
            if ($possibleEcho) {
                return false;
            }

            $contact = Contact::firstOrCreate(
                ['organization_id' => $instance->organization_id, 'phone' => $phone],
                ['contact_type' => 'unknown', 'metadata' => ['source' => 'whatsapp']],
            );
            $contact = Contact::where('organization_id', $instance->organization_id)
                ->whereKey($contact->id)->lockForUpdate()->firstOrFail();

            $conversation = Conversation::where('organization_id', $instance->organization_id)
                ->where('whatsapp_instance_id', $instance->id)->where('contact_id', $contact->id)
                ->where('origin', 'whatsapp')
                ->where(function ($query) {
                    $query->whereIn('status', ['waiting', 'open', 'pending_contact', 'pending_agent', 'transferred', 'analysis', 'paused'])
                        ->orWhere(function ($closed) {
                            $closed->where('status', 'closed')->where('closed_at', '>=', now()->subHours(24));
                        });
                })->latest('last_message_at')->latest('id')->lockForUpdate()->first();

            if (! $conversation) {
                $department = $this->conversations->getDefaultDepartment($instance->organization);
                $conversation = Conversation::create([
                    'organization_id' => $instance->organization_id,
                    'whatsapp_instance_id' => $instance->id,
                    'contact_id' => $contact->id,
                    'current_department_id' => $department->id,
                    'status' => 'pending_agent',
                    'priority' => 'normal',
                    'origin' => 'whatsapp',
                    'unread_count' => 0,
                ]);
            }

            $wasHuman = $conversation->requires_human && ! $conversation->bot_enabled
                && data_get($conversation->metadata, 'services_context.handoff') === true;
            $metadata = $conversation->metadata ?? [];
            if (! $wasHuman) {
                foreach (['services_context', 'guided_scheduling'] as $key) {
                    $context = (array) ($metadata[$key] ?? []);
                    $context['version'] = (int) ($context['version'] ?? 0) + 1;
                    $context['generation'] = (int) ($context['generation'] ?? 0) + 1;
                    $context['handoff'] = true;
                    $context['handoff_at'] = now()->toISOString();
                    $context['handoff_reason'] = 'whatsapp_external';
                    $metadata[$key] = $context;
                }
            }
            $sentAt = Carbon::parse($data['received_at'] ?? now());
            $latest = ! $conversation->last_message_at || $sentAt->gte($conversation->last_message_at);
            $conversation->forceFill([
                'status' => $conversation->status === 'closed' ? 'pending_agent' : $conversation->status,
                'closed_at' => null,
                'closed_by' => null,
                'requires_human' => true,
                'bot_enabled' => false,
                'metadata' => $metadata,
                ...($latest ? ['last_message' => $data['body'] ?? null, 'last_message_at' => $sentAt] : []),
            ])->save();

            $payload = $data['payload'] ?? [];
            $payload['source'] = 'whatsapp_external';
            $message = ConversationMessage::create([
                'organization_id' => $instance->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $instance->id,
                'external_message_id' => $id,
                'direction' => 'outbound',
                'sender_type' => 'attendant',
                'outbound_source' => OutboundMessageSource::Human->value,
                'outbound_purpose' => OutboundMessagePurpose::Conversation->value,
                'outbound_priority' => OutboundMessagePriority::Normal->value,
                'governor_status' => GovernorStatus::Allowed->value,
                'contact_phone' => $phone,
                'message_type' => $data['message_type'] ?? 'text',
                'body' => $data['body'] ?? null,
                'media_url' => $data['media_url'] ?? null,
                'media_mime_type' => $data['media_mime_type'] ?? null,
                'status' => 'sent',
                'sent_at' => $sentAt,
                'payload' => $payload,
            ]);
            $conversation->events()->create([
                'organization_id' => $instance->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'message.external_sent',
                'description' => 'Mensagem enviada diretamente pelo WhatsApp.',
                'metadata' => ['message_id' => $message->id, 'external_message_id' => $id],
            ]);

            if (! $wasHuman) {
                $this->pendingAutomation->cancelForHumanTakeover($conversation);
            }

            return true;
        }, attempts: 3);

        if ($message && filled($message->media_url)) {
            CaptureInboundConversationAttachment::dispatch($message->id, (int) $instance->organization_id)->afterCommit();
        }

        return $resolved;
    }
}
