<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\StaffMember;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class InternalServiceFlowService
{
    public function __construct(
        private readonly AutomationSettingsService $settingsService,
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessageService $messageService,
        private readonly OutboundMessageRetryService $outboundMessageRetryService,
    ) {
    }

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization.departments']);

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);
        $body = (string) ($inboundMessage->body ?? '');
        $shortcutCommand = $this->normalizeShortcutCommand($body);

        if ($shortcutCommand !== null && ! $settings['internal_service_enabled']) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                'O atendimento interno por atalho esta desativado nesta instancia no momento. Ative o modulo interno nas configuracoes do WhatsApp para usar /etec, /interno ou /professor.',
                'internal_service.shortcut_disabled',
                'Contato tentou usar atalho interno com modulo desativado.',
                ['source' => 'internal_service']
            );

            return true;
        }

        if (! $settings['internal_service_enabled']) {
            return false;
        }

        if ($shortcutCommand !== null) {
            return $this->startShortcutFlow($conversation, $inboundMessage, $settings);
        }

        if ((bool) ($conversation->metadata['awaiting_department_selection'] ?? false)
            && ! $this->isAwaitingInternalFlow($conversation)) {
            return false;
        }

        if ($this->isAwaitingInternalTicketIntake($conversation)) {
            return $this->handleInternalTicketIntake($conversation, $inboundMessage);
        }

        if ($this->isAwaitingInternalTicketDepartmentSelection($conversation)) {
            return $this->handleInternalTicketDepartmentSelection($conversation, $inboundMessage);
        }

        if ($this->isAwaitingInternalMenuChoice($conversation)) {
            return $this->handleInternalMenuChoice($conversation, $inboundMessage, $settings);
        }

        if ($this->isAwaitingInternalDepartmentSelection($conversation)) {
            return $this->handleInternalDepartmentSelection($conversation, $inboundMessage, $settings);
        }

        if ($this->isAwaitingInternalRegistration($conversation)) {
            return $this->handleInternalRegistration($conversation, $inboundMessage, $settings);
        }

        return false;
    }

    private function startShortcutFlow(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $staffMember = $this->resolveTrustedInternalIdentity($conversation->contact);

        if ($staffMember) {
            $this->markContactAsInternal($conversation->contact, $staffMember, true);

            return $this->promptInternalEntryMenu($conversation, $inboundMessage, $settings, $staffMember);
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate((string) $settings['internal_service_registration_prompt'], $conversation),
            'internal_service.registration_prompted',
            'Solicitacao de matricula interna enviada ao contato pelo atalho.',
            ['source' => 'internal_service']
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'awaiting_internal_registration' => true,
                'internal_shortcut_triggered_at' => now()->toISOString(),
            ]),
        ])->save();

        return true;
    }

    private function handleInternalRegistration(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $body = trim((string) ($inboundMessage->body ?? ''));

        if ($body === '0') {
            return $this->promptExternalDepartmentMenu($conversation, $inboundMessage);
        }

        $staffMember = StaffMember::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('is_active', true)
            ->where('registration_code', $body)
            ->first();

        if (! $staffMember) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                $this->settingsService->renderTemplate((string) $settings['internal_service_invalid_registration_message'], $conversation),
                'internal_service.registration_invalid',
                'Contato informou matricula interna invalida.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $this->markContactAsInternal($conversation->contact, $staffMember, false);

        return $this->promptInternalEntryMenu($conversation, $inboundMessage, $settings, $staffMember);
    }

    private function handleInternalMenuChoice(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $choice = $this->normalizeInternalEntryChoice((string) ($inboundMessage->body ?? ''));

        if ($choice === 'request') {
            return $this->promptInternalDepartmentMenu(
                $conversation,
                $inboundMessage,
                'Solicitacao interna identificada. Escolha o departamento desejado:'
            );
        }

        if ($choice === 'ticket') {
            return $this->promptTicketDepartmentMenu($conversation, $inboundMessage);
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            "Opcao invalida.\n\n" . $this->buildInternalEntryMenuMessage($conversation, (string) $settings['internal_service_menu_intro']),
            'internal_service.menu_invalid',
            'Contato respondeu com opcao invalida no menu principal do atendimento interno.',
            ['source' => 'internal_service']
        );

        return true;
    }

    private function handleInternalDepartmentSelection(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $departments = $this->internalDepartments($conversation);
        $selectedDepartment = $this->resolveDepartmentSelection($departments, (string) ($inboundMessage->body ?? ''));

        if (! $selectedDepartment) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                "Opcao invalida.\n\n" . $this->buildMenuMessage($conversation, $departments, 'Solicitacao interna identificada. Escolha o departamento desejado:'),
                'internal_service.department_invalid',
                'Contato respondeu com opcao invalida no menu interno.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $conversation->forceFill([
            'current_department_id' => $selectedDepartment->id,
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'internal_request_type' => 'request',
                'requester_name' => $conversation->contact?->name,
                'requester_phone' => $conversation->contact?->phone,
            ]),
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $selectedDepartment->id,
            'event_type' => 'conversation.internal_department_selected',
            'description' => 'Contato interno escolheu o departamento para atendimento.',
            'to_department_id' => $selectedDepartment->id,
            'metadata' => [
                'message_id' => $inboundMessage->id,
                'department_name' => $selectedDepartment->name,
            ],
        ]);

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate(
                (string) $settings['internal_service_confirmation_message'],
                $conversation,
                ['department' => $selectedDepartment->name]
            ),
            'internal_service.department_confirmed',
            'Confirmacao de departamento interno enviada ao contato.',
            ['source' => 'internal_service']
        );

        $this->sendDepartmentInitialMessageIfConfigured($conversation, $inboundMessage, $selectedDepartment);

        return true;
    }

    private function handleInternalTicketDepartmentSelection(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $departments = $this->ticketDepartments($conversation);
        $selectedDepartment = $this->resolveDepartmentSelection($departments, (string) ($inboundMessage->body ?? ''));

        if (! $selectedDepartment) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                "Opcao invalida.\n\n" . $this->buildMenuMessage($conversation, $departments, 'Chamado identificado. Escolha o departamento desejado:'),
                'internal_service.ticket_department_invalid',
                'Contato respondeu com opcao invalida no menu de departamentos do chamado.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            "Perfeito. Vamos abrir seu chamado para {$selectedDepartment->name}.\n\n1/3 Informe uma descricao curta do problema.",
            'internal_service.ticket_intake_summary_prompted',
            'Coleta da descricao inicial do chamado enviada ao contato.',
            ['source' => 'internal_service']
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'internal_request_type' => 'ticket',
                'internal_ticket_department_id' => $selectedDepartment->id,
                'awaiting_internal_ticket_intake' => true,
                'internal_ticket_intake_step' => 'summary',
            ]),
        ])->save();

        return true;
    }

    private function handleInternalTicketIntake(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $body = trim((string) ($inboundMessage->body ?? ''));
        $metadata = $conversation->metadata ?? [];

        if ($body === '') {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                'Preciso dessa informacao para continuar o chamado. Envie a resposta da etapa atual.',
                'internal_service.ticket_intake_invalid',
                'Contato enviou resposta vazia durante a abertura do chamado.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $step = (string) ($metadata['internal_ticket_intake_step'] ?? 'summary');

        if ($step === 'summary') {
            $conversation->forceFill([
                'metadata' => array_merge($metadata, [
                    'internal_ticket_summary' => $body,
                    'internal_ticket_intake_step' => 'location',
                ]),
            ])->save();

            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                '2/3 Informe a sala, ambiente ou equipamento afetado.',
                'internal_service.ticket_intake_location_prompted',
                'Coleta da localizacao do chamado enviada ao contato.',
                ['source' => 'internal_service']
            );

            return true;
        }

        if ($step === 'location') {
            $conversation->forceFill([
                'metadata' => array_merge($metadata, [
                    'internal_ticket_location' => $body,
                    'internal_ticket_intake_step' => 'details',
                ]),
            ])->save();

            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                '3/3 Conte o que ocorreu ou como o problema acontece.',
                'internal_service.ticket_intake_details_prompted',
                'Coleta dos detalhes finais do chamado enviada ao contato.',
                ['source' => 'internal_service']
            );

            return true;
        }

        return $this->finalizeInternalTicket($conversation, $inboundMessage, $body);
    }

    private function finalizeInternalTicket(Conversation $conversation, ConversationMessage $inboundMessage, string $details): bool
    {
        $metadata = $conversation->metadata ?? [];
        $departmentId = $metadata['internal_ticket_department_id'] ?? null;
        $department = $departmentId
            ? Department::query()
                ->where('organization_id', $conversation->organization_id)
                ->where('is_active', true)
                ->where('is_ticket_department', true)
                ->find($departmentId)
            : null;

        if (! $department) {
            return $this->promptTicketDepartmentMenu($conversation, $inboundMessage);
        }

        $summary = trim((string) ($metadata['internal_ticket_summary'] ?? 'Chamado interno'));
        $location = trim((string) ($metadata['internal_ticket_location'] ?? 'Nao informado'));

        $conversation->forceFill([
            'current_department_id' => $department->id,
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
            'subject' => Str::limit($summary, 255, ''),
            'metadata' => array_merge($this->clearInternalFlowMetadata($metadata), [
                'service_audience' => 'internal',
                'internal_request_type' => 'ticket',
                'requester_name' => $conversation->contact?->name,
                'requester_phone' => $conversation->contact?->phone,
                'internal_ticket_summary' => $summary,
                'internal_ticket_location' => $location,
                'internal_ticket_details' => $details,
                'internal_ticket_opened_at' => now()->toISOString(),
                'internal_ticket_opened_via' => 'whatsapp_shortcut',
            ]),
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $department->id,
            'event_type' => 'conversation.internal_ticket_created',
            'description' => 'Chamado interno aberto pelo WhatsApp com atalho.',
            'to_department_id' => $department->id,
            'metadata' => [
                'message_id' => $inboundMessage->id,
                'department_name' => $department->name,
                'summary' => $summary,
                'location' => $location,
            ],
        ]);

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            "Chamado {$conversation->internalReferenceCode()} aberto para {$department->name}.\nResumo: {$summary}\nLocal: {$location}\nEm breve o setor responsavel fara o retorno.",
            'internal_service.ticket_created',
            'Confirmacao de abertura de chamado enviada ao contato.',
            ['source' => 'internal_service']
        );

        $this->sendDepartmentInitialMessageIfConfigured($conversation, $inboundMessage, $department);

        return true;
    }

    private function promptInternalEntryMenu(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        array $settings,
        StaffMember $staffMember
    ): bool {
        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->buildInternalEntryMenuMessage($conversation, (string) $settings['internal_service_menu_intro']),
            'internal_service.menu_prompted',
            'Menu principal do atendimento interno enviado ao contato.',
            [
                'source' => 'internal_service',
                'staff_member_id' => $staffMember->id,
            ]
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'awaiting_internal_menu_choice' => true,
            ]),
        ])->save();

        return true;
    }

    private function promptInternalDepartmentMenu(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        string $intro
    ): bool {
        $departments = $this->internalDepartments($conversation);

        if ($departments->isEmpty()) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                'Nao encontrei departamentos habilitados para solicitacao interna no momento.',
                'internal_service.no_departments',
                'Fluxo interno sem departamentos disponiveis para solicitacao.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->buildMenuMessage($conversation, $departments, $intro),
            'internal_service.department_prompted',
            'Menu de departamentos internos enviado ao contato.',
            ['source' => 'internal_service']
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'awaiting_internal_department_selection' => true,
                'internal_request_type' => 'request',
            ]),
        ])->save();

        return true;
    }

    private function promptTicketDepartmentMenu(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $departments = $this->ticketDepartments($conversation);

        if ($departments->isEmpty()) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                'Nao encontrei departamentos habilitados para chamados no momento.',
                'internal_service.no_ticket_departments',
                'Fluxo interno sem departamentos disponiveis para chamados.',
                ['source' => 'internal_service']
            );

            return true;
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->buildMenuMessage($conversation, $departments, 'Chamado identificado. Escolha o departamento desejado:'),
            'internal_service.ticket_department_prompted',
            'Menu de departamentos de chamados enviado ao contato.',
            ['source' => 'internal_service']
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'awaiting_internal_ticket_department_selection' => true,
                'internal_request_type' => 'ticket',
            ]),
        ])->save();

        return true;
    }

    private function promptExternalDepartmentMenu(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $departments = $this->publicDepartments($conversation);
        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if ($departments->isEmpty()) {
            $conversation->forceFill([
                'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                    'service_audience' => 'external',
                ]),
            ])->save();

            return true;
        }

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), DepartmentSelectionService::awaitingMetadata(), [
                'service_audience' => 'external',
                'department_selection_prompted_at' => now()->toISOString(),
            ]),
        ])->save();

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->buildMenuMessage($conversation, $departments, (string) $settings['reopen_department_menu_intro']),
            'department_selection.prompted',
            'Menu de departamentos enviado para o atendimento externo.',
            ['source' => 'department_selection']
        );

        return true;
    }

    private function markContactAsInternal(Contact $contact, StaffMember $staffMember, bool $trustedByPhone): void
    {
        $metadata = $contact->metadata ?? [];

        $contact->forceFill([
            'contact_type' => 'employee',
            'name' => $contact->name ?: $staffMember->name,
            'metadata' => array_merge($metadata, [
                'internal_identity_type' => 'staff_member',
                'internal_identity_id' => $staffMember->id,
                'internal_staff_type' => $staffMember->staff_type,
                'internal_registration_code' => $staffMember->registration_code,
                'internal_verified_at' => now()->toISOString(),
                'internal_trusted_by_phone' => $trustedByPhone,
            ]),
        ])->save();
    }

    private function resolveTrustedInternalIdentity(Contact $contact): ?StaffMember
    {
        $metadata = $contact->metadata ?? [];

        if (($metadata['internal_identity_type'] ?? null) === 'staff_member' && filled($metadata['internal_identity_id'] ?? null)) {
            return StaffMember::query()
                ->whereKey($metadata['internal_identity_id'])
                ->where('organization_id', $contact->organization_id)
                ->where('is_active', true)
                ->first();
        }

        if (blank($contact->phone)) {
            return null;
        }

        return StaffMember::query()
            ->where('organization_id', $contact->organization_id)
            ->where('is_active', true)
            ->get()
            ->first(fn (StaffMember $staffMember) => $this->normalizePhone($staffMember->phone) === $this->normalizePhone($contact->phone));
    }

    /**
     * @return Collection<int, Department>
     */
    private function publicDepartments(Conversation $conversation): Collection
    {
        return $conversation->organization->departments()
            ->where('is_active', true)
            ->where('is_public_entry', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Department>
     */
    private function internalDepartments(Conversation $conversation): Collection
    {
        return $conversation->organization->departments()
            ->where('is_active', true)
            ->where('is_internal_entry', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Department>
     */
    private function ticketDepartments(Conversation $conversation): Collection
    {
        return $conversation->organization->departments()
            ->where('is_active', true)
            ->where('is_ticket_department', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    private function sendSystemMessage(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        string $body,
        string $eventType,
        string $description,
        array $payload = []
    ): void {
        $message = $this->messageService->createSystemOutboundMessage($conversation, $body, array_merge([
            'trigger_message_id' => $inboundMessage->id,
            'event_type' => $eventType,
        ], $payload));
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
                    'O provider WhatsApp retornou erro ao enviar mensagem do modulo interno.',
                    $response['status'] ?? null,
                    $response['body'] ?? null
                );
                $this->messageService->markAsFailed($message, $errorPayload);
                $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'internal_service.auto_retry.scheduled');
                $this->registerFailedEvent($conversation, $message, $eventType . '.failed');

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
            Log::warning('Internal service message failed.', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                'Falha inesperada ao enviar mensagem do modulo interno.',
                null,
                [
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]
            );
            $this->messageService->markAsFailed($message, $errorPayload);
            $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'internal_service.auto_retry.scheduled');
            $this->registerFailedEvent($conversation, $message, $eventType . '.failed');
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

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate(
                (string) $department->initialMessage(),
                $conversation,
                ['department' => $department->name]
            ),
            'department.initial_message',
            'Mensagem inicial do departamento enviada ao contato.',
            ['source' => 'department_initial_message']
        );
    }

    private function registerFailedEvent(Conversation $conversation, ConversationMessage $message, string $eventType): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'event_type' => $eventType,
            'description' => 'Falha ao enviar mensagem do fluxo de atendimento interno.',
            'metadata' => [
                'message_id' => $message->id,
            ],
        ]);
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

    private function buildInternalEntryMenuMessage(Conversation $conversation, string $intro): string
    {
        return implode("\n", [
            $this->settingsService->renderTemplate($intro, $conversation),
            '1. Solicitacao interna',
            '2. Chamado / ticket',
            '',
            'Responda com o numero da opcao desejada.',
        ]);
    }

    private function resolveDepartmentSelection(Collection $departments, string $body): ?Department
    {
        $normalizedBody = trim($body);

        if ($normalizedBody === '') {
            return null;
        }

        if (ctype_digit($normalizedBody)) {
            return $departments->values()->get(((int) $normalizedBody) - 1);
        }

        $normalizedBody = Str::lower(Str::ascii($normalizedBody));

        return $departments->first(function (Department $department) use ($normalizedBody) {
            return in_array($normalizedBody, [
                Str::lower(Str::ascii($department->name)),
                Str::lower(Str::ascii($department->slug)),
            ], true);
        });
    }

    private function normalizeInternalEntryChoice(string $body): ?string
    {
        $normalized = Str::lower(Str::ascii(trim($body)));

        return match ($normalized) {
            '1', 'solicitacao', 'solicitacao interna' => 'request',
            '2', 'chamado', 'ticket', 'chamado / ticket' => 'ticket',
            default => null,
        };
    }

    private function isInternalShortcutCommand(string $body): bool
    {
        return $this->normalizeShortcutCommand($body) !== null;
    }

    private function normalizeShortcutCommand(string $body): ?string
    {
        $normalized = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $body) ?? $body;
        $normalized = Str::lower(Str::ascii(trim($normalized)));
        $normalized = preg_replace('/^[\/\\\\\s]+/', '', $normalized) ?? $normalized;

        return in_array($normalized, ['etec', 'interno', 'professor', 'atalho'], true)
            ? $normalized
            : null;
    }

    private function normalizePhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    private function isAwaitingInternalFlow(Conversation $conversation): bool
    {
        return $this->isAwaitingInternalRegistration($conversation)
            || $this->isAwaitingInternalMenuChoice($conversation)
            || $this->isAwaitingInternalDepartmentSelection($conversation)
            || $this->isAwaitingInternalTicketDepartmentSelection($conversation)
            || $this->isAwaitingInternalTicketIntake($conversation);
    }

    private function isAwaitingInternalRegistration(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_registration'] ?? false);
    }

    private function isAwaitingInternalMenuChoice(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false);
    }

    private function isAwaitingInternalDepartmentSelection(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_department_selection'] ?? false);
    }

    private function isAwaitingInternalTicketDepartmentSelection(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_ticket_department_selection'] ?? false);
    }

    private function isAwaitingInternalTicketIntake(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_ticket_intake'] ?? false);
    }

    private function clearInternalFlowMetadata(array $metadata): array
    {
        unset(
            $metadata['awaiting_internal_registration'],
            $metadata['awaiting_internal_menu_choice'],
            $metadata['awaiting_internal_department_selection'],
            $metadata['awaiting_internal_ticket_department_selection'],
            $metadata['awaiting_internal_ticket_intake'],
            $metadata['internal_ticket_intake_step'],
            $metadata['internal_ticket_department_id'],
            $metadata['awaiting_department_selection'],
            $metadata['department_selection_prompted_at'],
            $metadata['internal_shortcut_triggered_at']
        );

        return $metadata;
    }
}
