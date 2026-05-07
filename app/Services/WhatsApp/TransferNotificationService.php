<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class TransferNotificationService
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly BusinessHoursService $businessHoursService,
    ) {
    }

    public function notifyDepartmentTransfer(Conversation $conversation, Department $targetDepartment, ?User $actor, ?string $reason = null): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization']);

        if (! $this->canSendNotifications($conversation)) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada por falta de configuracao da instancia.', [
                'scope' => 'department',
            ]);

            return;
        }

        if (! $this->businessHoursService->isDepartmentOpen($targetDepartment)) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o departamento destino esta fora do horario.', [
                'scope' => 'department',
            ]);

            return;
        }

        $recipients = $targetDepartment->users()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->where('users.is_active', true)
            ->get()
            ->filter(fn (User $user) => filled($user->phone) && $this->businessHoursService->isUserAvailable($user))
            ->values();

        if ($recipients->isEmpty()) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Nenhum responsavel disponivel para receber notificacao por WhatsApp no departamento destino.', [
                'scope' => 'department',
            ]);

            return;
        }

        $message = $this->buildTransferMessage($conversation, $actor, $reason, $targetDepartment->name, null);

        $this->sendNotifications($conversation, $recipients, $message, $targetDepartment->id, 'department');
    }

    public function notifyUserTransfer(Conversation $conversation, User $targetUser, ?User $actor, ?string $reason = null): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization', 'currentDepartment']);

        if (! $this->canSendNotifications($conversation)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada por falta de configuracao da instancia.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        if (blank($targetUser->phone)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o atendente destino nao possui telefone cadastrado.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        if (! $this->businessHoursService->isUserAvailable($targetUser)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o atendente destino esta fora do horario configurado.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        $message = $this->buildTransferMessage($conversation, $actor, $reason, $conversation->currentDepartment?->name, $targetUser->name);

        $this->sendNotifications($conversation, collect([$targetUser]), $message, $conversation->current_department_id, 'user');
    }

    private function canSendNotifications(Conversation $conversation): bool
    {
        $instance = $conversation->whatsappInstance;

        return (bool) ($instance
            && $instance->is_active
            && filled($instance->base_url)
            && filled($instance->instance_key)
            && filled($instance->api_key));
    }

    /**
     * @param Collection<int, User> $recipients
     */
    private function sendNotifications(Conversation $conversation, Collection $recipients, string $message, int $departmentId, string $scope): void
    {
        foreach ($recipients as $recipient) {
            try {
                $response = $this->evolutionGoService->sendText(
                    $conversation->whatsappInstance,
                    (string) $recipient->phone,
                    $message
                );

                if (! ($response['ok'] ?? false)) {
                    $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.failed', 'Falha ao notificar destino por WhatsApp.', [
                        'scope' => $scope,
                        'target_user_id' => $recipient->id,
                        'phone' => $recipient->phone,
                        'status' => $response['status'] ?? null,
                    ]);

                    continue;
                }

                $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.sent', 'Destino notificado por WhatsApp com link do atendimento.', [
                    'scope' => $scope,
                    'target_user_id' => $recipient->id,
                    'phone' => $recipient->phone,
                    'external_message_id' => $response['external_message_id'] ?? null,
                ]);
            } catch (Throwable $exception) {
                Log::warning('Transfer WhatsApp notification failed.', [
                    'conversation_id' => $conversation->id,
                    'department_id' => $departmentId,
                    'target_user_id' => $recipient->id,
                    'scope' => $scope,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.failed', 'Falha inesperada ao notificar destino por WhatsApp.', [
                    'scope' => $scope,
                    'target_user_id' => $recipient->id,
                    'phone' => $recipient->phone,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    private function buildTransferMessage(
        Conversation $conversation,
        ?User $actor,
        ?string $reason,
        ?string $departmentName,
        ?string $targetUserName
    ): string {
        $contactName = $conversation->contact?->name ?: 'Contato sem nome';
        $phone = $conversation->contact?->phone ?: '-';
        $lastInboundMessage = $conversation->messages()
            ->where('direction', 'inbound')
            ->latest('id')
            ->value('body');
        $lastInboundMessage = filled($lastInboundMessage)
            ? trim((string) $lastInboundMessage)
            : trim((string) ($conversation->last_message ?: 'Sem mensagem do cliente.'));

        $portalPath = route('conversations.show', $conversation, false);
        $portalLink = rtrim((string) config('app.url'), '/') . $portalPath;

        $lines = array_filter([
            $targetUserName
                ? 'Atendimento transferido para ' . $targetUserName . '.'
                : 'Atendimento encaminhado para ' . ($departmentName ?: 'o departamento de destino') . '.',
            'Cliente: ' . $contactName,
            'Telefone: ' . $phone,
            $departmentName ? 'Departamento: ' . $departmentName : null,
            $actor?->name ? 'Encaminhado por: ' . $actor->name : null,
            filled($reason) ? 'Motivo: ' . trim((string) $reason) : null,
            'Ultima mensagem do cliente: "' . $lastInboundMessage . '"',
            filled($conversation->ai_summary) ? 'Resumo: ' . trim((string) $conversation->ai_summary) : null,
            'Abrir atendimento: ' . $portalLink,
        ]);

        return implode("\n", $lines);
    }

    private function registerEvent(Conversation $conversation, int $departmentId, string $eventType, string $description, array $metadata = []): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $departmentId,
            'event_type' => $eventType,
            'description' => $description,
            'metadata' => $metadata,
        ]);
    }
}
