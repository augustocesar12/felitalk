<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Services\Events\EventSalesFlowService;
use App\Services\Payments\SalesMenuService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DepartmentSelectionService
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessageService $messageService,
        private readonly AutomationSettingsService $settingsService,
        private readonly OutboundMessageRetryService $outboundMessageRetryService,
        private readonly SalesMenuService $salesMenuService,
        private readonly EventSalesFlowService $eventSalesFlowService,
    ) {}

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization.departments']);

        if (! $this->isAwaitingDepartmentSelection($conversation)) {
            return false;
        }

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if (! $settings['reopen_department_menu_enabled']) {
            $conversation->forceFill([
                'metadata' => $this->clearDepartmentSelectionMetadata($conversation->metadata ?? []),
            ])->save();

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'department_selection.skipped_disabled',
                'description' => 'Reabertura tratada sem menu porque a selecao de departamento esta desativada.',
                'metadata' => [
                    'message_id' => $inboundMessage->id,
                ],
            ]);

            return true;
        }

        $departments = $this->activeDepartments($conversation);

        if ($departments->isEmpty()) {
            $conversation->forceFill([
                'metadata' => $this->clearDepartmentSelectionMetadata($conversation->metadata ?? []),
            ])->save();

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'department_selection.skipped_no_public_departments',
                'description' => 'Reabertura tratada sem menu porque nao ha departamentos publicos disponiveis.',
                'metadata' => [
                    'message_id' => $inboundMessage->id,
                ],
            ]);

            return true;
        }

        $metadata = $conversation->metadata ?? [];

        if (blank($metadata['department_selection_prompted_at'] ?? null)) {
            $this->sendDepartmentMenu(
                $conversation,
                $inboundMessage,
                $this->buildMenuMessage($conversation, $departments, (string) $settings['reopen_department_menu_intro']),
                'department_selection.prompted',
                'Menu de departamentos enviado para reiniciar o atendimento.'
            );

            $conversation->forceFill([
                'metadata' => array_merge($metadata, [
                    'department_selection_prompted_at' => now()->toISOString(),
                ]),
            ])->save();

            return true;
        }

        $selectedDepartment = $this->resolveDepartmentSelection($departments, (string) ($inboundMessage->body ?? ''));

        if (! $selectedDepartment) {
            $this->sendDepartmentMenu(
                $conversation,
                $inboundMessage,
                "Opcao invalida.\n\n".$this->buildMenuMessage($conversation, $departments, (string) $settings['reopen_department_menu_intro']),
                'department_selection.invalid',
                'Cliente respondeu com opcao invalida no menu de departamentos.'
            );

            return true;
        }

        $conversation->forceFill([
            'current_department_id' => $selectedDepartment->id,
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
            'metadata' => $this->clearDepartmentSelectionMetadata($metadata),
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $selectedDepartment->id,
            'event_type' => 'conversation.department_selected',
            'description' => 'Cliente escolheu o departamento para um novo atendimento.',
            'to_department_id' => $selectedDepartment->id,
            'metadata' => [
                'message_id' => $inboundMessage->id,
                'department_id' => $selectedDepartment->id,
                'department_name' => $selectedDepartment->name,
            ],
        ]);

        $this->sendDepartmentMenu(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate(
                (string) $settings['reopen_department_confirmation_message'],
                $conversation,
                ['department' => $selectedDepartment->name]
            ),
            'department_selection.confirmed',
            'Confirmacao de departamento enviada ao cliente.'
        );

        $this->sendDepartmentInitialMessageIfConfigured($conversation, $inboundMessage, $selectedDepartment);

        $freshConversation = $conversation->fresh(['currentDepartment.paymentProducts', 'contact', 'whatsappInstance']);
        $promptedEventSales = $this->eventSalesFlowService->promptIfEligible($freshConversation, $inboundMessage);
        $promptedSalesMenu = $promptedEventSales
            || $this->salesMenuService->promptMenuIfEligible($freshConversation, $inboundMessage, true);

        if (! $promptedSalesMenu) {
            Log::info('Sales menu was not prompted after department selection.', [
                'conversation_id' => $freshConversation?->id,
                'department_id' => $freshConversation?->current_department_id,
                'department_name' => $freshConversation?->currentDepartment?->name,
                'eligibility' => $this->salesMenuService->menuEligibilitySnapshot($freshConversation?->currentDepartment),
                'event_sales_eligibility' => $this->eventSalesFlowService->eligibilitySnapshot($freshConversation),
            ]);
        }

        return true;
    }

    public static function awaitingMetadata(): array
    {
        return [
            'awaiting_department_selection' => true,
            'department_selection_prompted_at' => null,
        ];
    }

    private function isAwaitingDepartmentSelection(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_department_selection'] ?? false);
    }

    /**
     * @return Collection<int, Department>
     */
    private function activeDepartments(Conversation $conversation): Collection
    {
        return $conversation->organization->departments()
            ->where('is_active', true)
            ->where('is_public_entry', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    private function buildMenuMessage(Conversation $conversation, Collection $departments, string $intro): string
    {
        $lines = [
            $this->settingsService->renderTemplate($intro, $conversation),
        ];

        foreach ($departments->values() as $index => $department) {
            $lines[] = sprintf('%d. %s', $index + 1, $department->name);
        }

        $lines[] = '';
        $lines[] = 'Responda com o numero da opcao desejada.';

        return implode("\n", $lines);
    }

    private function resolveDepartmentSelection(Collection $departments, string $body): ?Department
    {
        $normalizedBody = trim($body);

        if ($normalizedBody === '') {
            return null;
        }

        if (ctype_digit($normalizedBody)) {
            $index = (int) $normalizedBody - 1;

            return $departments->values()->get($index);
        }

        $normalizedBody = Str::lower(Str::ascii($normalizedBody));

        return $departments->first(function (Department $department) use ($normalizedBody) {
            $candidates = [
                Str::lower(Str::ascii($department->name)),
                Str::lower(Str::ascii($department->slug)),
            ];

            return in_array($normalizedBody, $candidates, true);
        });
    }

    private function clearDepartmentSelectionMetadata(array $metadata): array
    {
        unset(
            $metadata['awaiting_department_selection'],
            $metadata['department_selection_prompted_at'],
            $metadata['reopened_after_close_at'],
            $metadata['awaiting_sales_menu_choice'],
            $metadata['sales_menu_prompted_at'],
            $metadata['sales_menu_handoff_to_human'],
            $metadata['event_sales_flow_active'],
            $metadata['event_sales_flow_step'],
            $metadata['event_sales_flow_data'],
            $metadata['event_sales_started_by_user_id'],
            $metadata['event_sales_started_at'],
            $metadata['event_sales_handoff_to_human'],
            $metadata['payment_flow_active'],
            $metadata['payment_flow_step'],
            $metadata['payment_flow_started_by_user_id'],
            $metadata['payment_flow_started_at'],
            $metadata['payment_flow_department_id'],
            $metadata['payment_flow_data'],
            $metadata['payment_recovery_active'],
            $metadata['payment_recovery_step'],
            $metadata['payment_recovery_payment_id'],
            $metadata['payment_recovery_event_cart_id'],
            $metadata['existing_payment_action_active'],
            $metadata['existing_payment_id'],
            $metadata['existing_payment_event_cart_id'],
            $metadata['post_payment_purchase_active'],
            $metadata['post_payment_payment_id'],
            $metadata['canceled_purchase_action_active']
        );

        return $metadata;
    }

    private function sendDepartmentMenu(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        string $body,
        string $eventType,
        string $description
    ): void {
        $message = $this->messageService->createSystemOutboundMessage($conversation, $body, [
            'source' => 'department_selection',
            'trigger_message_id' => $inboundMessage->id,
            'event_type' => $eventType,
        ]);
        $instance = $conversation->whatsappInstance;

        try {
            $response = $instance?->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $inboundMessage->contact_phone),
                    $body
                )
                : $this->evolutionGoService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $inboundMessage->contact_phone),
                    $body
                );

            if (! $response['ok']) {
                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    'O provider WhatsApp retornou erro ao enviar a mensagem de selecao de departamento.',
                    $response['status'] ?? null,
                    $response['body'] ?? null
                );
                $this->messageService->markAsFailed($message, $errorPayload);
                $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'department_selection.auto_retry.scheduled');

                $this->registerFailedEvent($conversation, $message, $eventType.'.failed');

                return;
            }

            $this->messageService->markAsSent($message, $response);
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => $eventType,
                'description' => $description,
                'metadata' => [
                    'message_id' => $message->id,
                    'trigger_message_id' => $inboundMessage->id,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Department selection message failed.', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                'Falha inesperada ao enviar a mensagem de selecao de departamento.',
                null,
                [
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]
            );
            $this->messageService->markAsFailed($message, $errorPayload);
            $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'department_selection.auto_retry.scheduled');

            $this->registerFailedEvent($conversation, $message, $eventType.'.failed');
        }
    }

    private function sendDepartmentInitialMessageIfConfigured(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        Department $department
    ): void {
        if (! filled($department->initialMessage())) {
            return;
        }

        $this->sendDepartmentMenu(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate(
                (string) $department->initialMessage(),
                $conversation,
                ['department' => $department->name]
            ),
            'department.initial_message',
            'Mensagem inicial do departamento enviada ao cliente.'
        );
    }

    private function registerFailedEvent(Conversation $conversation, ConversationMessage $message, string $eventType): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'event_type' => $eventType,
            'description' => 'Falha ao enviar mensagem automatica de selecao de departamento.',
            'metadata' => [
                'message_id' => $message->id,
            ],
        ]);
    }
}
