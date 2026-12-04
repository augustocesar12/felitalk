<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\User;
use App\Services\Notifications\PortalNotificationService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AntiLoopPauseService
{
    public function latest(int $organizationId, int $instanceId, int $conversationId): ?ConversationEvent
    {
        return ConversationEvent::query()
            ->where('organization_id', $organizationId)
            ->where('conversation_id', $conversationId)
            ->where('metadata->whatsapp_instance_id', $instanceId)
            ->whereIn('event_type', ['conversation.anti_loop_paused', 'conversation.anti_loop_released'])
            ->latest('id')
            ->first();
    }

    public function isActive(?ConversationEvent $event): bool
    {
        return $event?->event_type === 'conversation.anti_loop_paused'
            && $event->created_at->copy()->addSeconds(AntiLoopPolicy::PAUSE_SECONDS)->gt(now());
    }

    public function recordDetection(OutboundMessageIntent $intent): ConversationEvent
    {
        return DB::transaction(function () use ($intent): ConversationEvent {
            $conversation = $this->lockConversation($intent->organizationId, $intent->whatsappInstanceId, $intent->conversationId);
            $latest = $this->latest($intent->organizationId, $intent->whatsappInstanceId, $intent->conversationId);
            if ($latest !== null && $this->isActive($latest)) {
                return $latest;
            }

            $event = $conversation->events()->create([
                'organization_id' => $intent->organizationId,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'conversation.anti_loop_paused',
                'description' => 'Respostas automáticas pausadas por possível loop.',
                'metadata' => [
                    'whatsapp_instance_id' => $intent->whatsappInstanceId,
                    'anchor_message_id' => $intent->messageId,
                    'pause_seconds' => AntiLoopPolicy::PAUSE_SECONDS,
                ],
            ]);

            $permissions = app(ConversationPermissionService::class);
            $recipients = User::query()
                ->where('organization_id', $intent->organizationId)
                ->where('is_active', true)
                ->where(function ($query) use ($conversation): void {
                    $query->whereIn('role', [User::ROLE_ADMIN, User::ROLE_MANAGER])
                        ->orWhere('id', $conversation->assigned_user_id)
                        ->orWhereHas('departments', fn ($departments) => $departments
                            ->where('departments.id', $conversation->current_department_id)
                            ->where('department_user.is_active', true));
                })
                ->get()
                ->filter(fn (User $user): bool => $permissions->canReply($user, $conversation));

            // Database notification only; do not contact WhatsApp or automation webhooks.
            app(PortalNotificationService::class)->notifyUsers(
                $recipients,
                'Possível loop de automação',
                'As respostas automáticas desta conversa foram pausadas temporariamente. Verifique o atendimento.',
                route('conversations.show', $conversation),
                'operacional',
                'blue',
                ['conversation_id' => $conversation->id, 'anti_loop_event_id' => $event->id],
            );

            // Read the database timestamp, including its actual stored precision.
            return $event->refresh();
        }, 1);
    }

    public function release(User $actor, int $organizationId, int $instanceId, int $conversationId, string $reason): void
    {
        if (! $actor->exists || ! $actor->is_platform_admin || ! $actor->is_active || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Active platform administrator and audit reason required.');
        }

        DB::transaction(function () use ($actor, $organizationId, $instanceId, $conversationId, $reason): void {
            $conversation = $this->lockConversation($organizationId, $instanceId, $conversationId);
            $latest = $this->latest($organizationId, $instanceId, $conversationId);
            if (! $this->isActive($latest)) {
                throw new InvalidArgumentException('No active anti-loop pause for this conversation.');
            }

            $conversation->events()->create([
                'organization_id' => $organizationId,
                'department_id' => $conversation->current_department_id,
                'user_id' => $actor->id,
                'event_type' => 'conversation.anti_loop_released',
                'description' => 'Pausa anti-loop liberada por operador autorizado.',
                'metadata' => [
                    'whatsapp_instance_id' => $instanceId,
                    'pause_event_id' => $latest->id,
                    'reason' => trim($reason),
                ],
            ]);
        }, 1);
    }

    private function lockConversation(int $organizationId, int $instanceId, int $conversationId): Conversation
    {
        return Conversation::query()
            ->where('organization_id', $organizationId)
            ->where('whatsapp_instance_id', $instanceId)
            ->whereKey($conversationId)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
