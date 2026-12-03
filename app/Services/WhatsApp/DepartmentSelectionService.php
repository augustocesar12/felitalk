<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Services\Events\EventSalesFlowService;
use App\Services\Messaging\ContextualMessageIdentity;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Payments\SalesMenuService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DepartmentSelectionService
{
    public function __construct(
        private readonly MessageService $messageService,
        private readonly OutboundIntentService $outboundIntents,
        private readonly AutomationSettingsService $settingsService,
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
        $receptionKey = $this->initialReceptionKey($conversation);

        if (blank($metadata['department_selection_prompted_at'] ?? null)) {
            $this->sendDepartmentMenu(
                $conversation,
                $inboundMessage,
                $this->buildMenuMessage($conversation, $departments, (string) $settings['reopen_department_menu_intro']),
                'department_selection.prompted',
                'Menu de departamentos enviado para reiniciar o atendimento.',
                $receptionKey,
            );

            if ($receptionKey !== null) {
                // Dispatch/provider never runs under this short metadata lock.
                // A late producer must not overwrite a selection or reopen.
                DB::transaction(function () use ($conversation, $metadata): void {
                    $fresh = Conversation::query()->where('organization_id', $conversation->organization_id)
                        ->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                    $current = $fresh->metadata ?? [];
                    if (($current['awaiting_department_selection'] ?? false)
                        && ($current['department_selection_reception_cycle'] ?? null) === $metadata['department_selection_reception_cycle']
                        && blank($current['department_selection_prompted_at'] ?? null)) {
                        $fresh->forceFill(['metadata' => array_merge($current, [
                            'department_selection_prompted_at' => now()->toISOString(),
                        ])])->save();
                    }
                });
                $conversation->refresh();
            } else {
                $conversation->forceFill([
                    'metadata' => array_merge($metadata, [
                        'department_selection_prompted_at' => now()->toISOString(),
                    ]),
                ])->save();
            }

            return true;
        }

        $selectedDepartment = $this->resolveDepartmentSelection($departments, (string) ($inboundMessage->body ?? ''));

        if (! $selectedDepartment) {
            if ($receptionKey !== null) {
                $initial = $conversation->messages()->where('organization_id', $conversation->organization_id)
                    ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
                    ->where('idempotency_key', 'application:'.hash('sha256', $receptionKey))->first();
                // A burst while the first menu is pending, failed or uncertain
                // must not turn recovery into a new send with a different key.
                if ($initial && ! in_array($initial->status, ['sent', 'delivered', 'read', 'sent_simulated'], true)) {
                    $obsoletePending = $initial->status === 'pending'
                        && $initial->governor_status !== 'evaluation_failed'
                        && ! data_get($initial->payload, 'requires_reconciliation', false)
                        && app(ContextualMessageIdentity::class)->isObsolete(OutboundMessageIntent::fromMessage($initial), $conversation);
                    if (! $obsoletePending && ! ($initial->status === 'suppressed' && $initial->governor_reason_code === 'context_obsolete')) {
                        return true;
                    }
                }
            }
            $body = "Opcao invalida.\n\n".$this->buildMenuMessage($conversation, $departments, (string) $settings['reopen_department_menu_intro']);
            $this->sendDepartmentMenu(
                $conversation,
                $inboundMessage,
                $body,
                'department_selection.invalid',
                'Cliente respondeu com opcao invalida no menu de departamentos.',
                $this->invalidSelectionKey($conversation, $inboundMessage, $body),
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

        $reduceConfirmation = $settings['reduce_redundant_reception_messages']
            && trim((string) $settings['reopen_department_confirmation_message']) === AutomationSettingsService::DEFAULT_REOPEN_DEPARTMENT_CONFIRMATION_MESSAGE;
        if (! $reduceConfirmation) {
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
        }

        $this->sendDepartmentInitialMessageIfConfigured($conversation, $inboundMessage, $selectedDepartment);

        $freshConversation = $conversation->fresh(['currentDepartment.paymentProducts', 'contact', 'whatsappInstance']);
        $promptedEventSales = $this->eventSalesFlowService->promptIfEligible($freshConversation, $inboundMessage);
        $promptedSalesMenu = $promptedEventSales
            || $this->salesMenuService->promptMenuIfEligible($freshConversation, $inboundMessage, true);

        if ($reduceConfirmation && ! filled($selectedDepartment->initialMessage()) && ! $promptedSalesMenu) {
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
        }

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

    public static function initialReceptionMetadata(): array
    {
        return array_merge(self::awaitingMetadata(), [
            'department_selection_reception_cycle' => (string) Str::uuid(),
        ]);
    }

    private function initialReceptionKey(Conversation $conversation): ?string
    {
        $cycle = $conversation->metadata['department_selection_reception_cycle'] ?? null;

        return is_string($cycle) && $cycle !== ''
            ? 'department-reception:'.$conversation->organization_id.':'.$conversation->whatsapp_instance_id.':'.$conversation->id.':'.$cycle
            : null;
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
            '📋 *Escolha um departamento*',
            '',
            $this->settingsService->renderTemplate($intro, $conversation),
            '',
        ];

        foreach ($departments->values() as $index => $department) {
            $lines[] = sprintf('*%d.* %s', $index + 1, $department->name);
        }

        $lines[] = '';
        $lines[] = 'Responda com o *número da opção* desejada.';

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
            $metadata['department_selection_reception_cycle'],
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

    private function invalidSelectionKey(Conversation $conversation, ConversationMessage $inboundMessage, string $body): ?string
    {
        // Only a persisted inbound after a successfully sent menu is a new
        // feedback request. Bursts before delivery keep the original identity.
        $inbound = $conversation->messages()->where('organization_id', $conversation->organization_id)
            ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
            ->where('direction', 'inbound')->whereKey($inboundMessage->id)->first();
        if (! $inbound) {
            return null;
        }
        $identity = app(ContextualMessageIdentity::class)->capture($conversation, OutboundMessageSource::Automation,
            ['source' => 'department_selection', 'event_type' => 'department_selection.invalid'], $body);
        $menu = $conversation->messages()->where('organization_id', $conversation->organization_id)
            ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
            ->where('direction', 'outbound')->where('id', '<', $inbound->id)
            ->where('payload->event_type', 'department_selection.prompted')
            ->where('payload->contextual_identity->context', $identity['context'])
            ->where('payload->contextual_identity->options', $identity['options'])
            ->whereIn('status', ['sent', 'delivered', 'read', 'sent_simulated'])
            ->where('sent_at', '<=', $inbound->received_at ?? $inbound->created_at)
            ->latest('id')->first();
        if (! $menu || data_get($menu->payload, 'delivery_uncertain', false)
            || data_get($menu->payload, 'requires_reconciliation', false)) {
            return null;
        }

        return 'department-invalid:'.$conversation->organization_id.':'.$conversation->whatsapp_instance_id
            .':'.$conversation->id.':'.$menu->id.':'.$inbound->id;
    }

    private function sendDepartmentMenu(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        string $body,
        string $eventType,
        string $description,
        ?string $idempotencyKey = null,
    ): void {
        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Routing,
            [
                'source' => 'department_selection',
                'trigger_message_id' => $inboundMessage->id,
                'event_type' => $eventType,
                'menu_request_id' => $eventType === 'department_selection.invalid' ? $idempotencyKey : null,
            ],
            idempotencyKey: $idempotencyKey,
        );

        // An existing initial/feedback intent belongs to its original dispatch.
        // Do not reset evaluation_failed, replay a failed event or resend an
        // uncertain transport merely because another inbound arrived.
        if ($idempotencyKey !== null && ! $message->wasRecentlyCreated) {
            return;
        }

        try {
            $this->outboundIntents->request($message);
            $message->refresh();
            if ($message->status === 'failed') {
                $this->registerFailedEvent($conversation, $message, $eventType.'.failed');

                return;
            }

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => $message->status === 'sent' ? $eventType : $eventType.'.send_requested',
                'description' => $message->status === 'sent' ? $description : 'Envio da mensagem de selecao solicitado.',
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

            $this->messageService->markAsFailed($message, [
                'reason' => 'canonical_outbound_pipeline_failed',
                'exception' => $exception::class,
            ]);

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
