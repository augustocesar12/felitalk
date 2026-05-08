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
        private readonly MessageService $messageService,
        private readonly OutboundMessageRetryService $outboundMessageRetryService,
    ) {
    }

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization.departments']);

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if (! $settings['internal_service_enabled']) {
            return false;
        }

        if ((bool) ($conversation->metadata['awaiting_department_selection'] ?? false)
            && ! $this->isAwaitingInternalFlow($conversation)) {
            return false;
        }

        if ($this->isAwaitingInternalDepartmentSelection($conversation)) {
            return $this->handleInternalDepartmentSelection($conversation, $inboundMessage, $settings);
        }

        if ($this->isAwaitingInternalRegistration($conversation)) {
            return $this->handleInternalRegistration($conversation, $inboundMessage, $settings);
        }

        if ($this->isAwaitingInternalAudienceChoice($conversation)) {
            return $this->handleAudienceChoice($conversation, $inboundMessage, $settings);
        }

        $staffMember = $this->resolveTrustedInternalIdentity($conversation->contact);

        if ($staffMember) {
            $this->markContactAsInternal($conversation->contact, $staffMember, true);

            return $this->promptInternalDepartmentMenu($conversation, $inboundMessage, $settings, $staffMember);
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->settingsService->renderTemplate((string) $settings['internal_service_audience_prompt'], $conversation),
            'internal_service.audience_prompted',
            'Triagem inicial do atendimento interno enviada ao contato.',
            ['source' => 'internal_service']
        );

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [
                'awaiting_internal_audience_choice' => true,
            ]),
        ])->save();

        return true;
    }

    private function handleAudienceChoice(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $choice = $this->normalizeChoice((string) ($inboundMessage->body ?? ''));

        if ($choice === 'internal') {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                $this->settingsService->renderTemplate((string) $settings['internal_service_registration_prompt'], $conversation),
                'internal_service.registration_prompted',
                'Solicitacao de matricula interna enviada ao contato.',
                ['source' => 'internal_service']
            );

            $conversation->forceFill([
                'metadata' => array_merge($this->clearAudienceChoiceMetadata($conversation->metadata ?? []), [
                    'awaiting_internal_registration' => true,
                ]),
            ])->save();

            return true;
        }

        if ($choice === 'external') {
            return $this->promptExternalDepartmentMenu($conversation, $inboundMessage);
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            "Opcao invalida.\n\n" . $this->settingsService->renderTemplate((string) $settings['internal_service_audience_prompt'], $conversation),
            'internal_service.audience_invalid',
            'Resposta invalida para a triagem de atendimento interno.',
            ['source' => 'internal_service']
        );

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

        return $this->promptInternalDepartmentMenu($conversation, $inboundMessage, $settings, $staffMember);
    }

    private function handleInternalDepartmentSelection(Conversation $conversation, ConversationMessage $inboundMessage, array $settings): bool
    {
        $departments = $this->internalDepartments($conversation);
        $selectedDepartment = $this->resolveDepartmentSelection($departments, (string) ($inboundMessage->body ?? ''));

        if (! $selectedDepartment) {
            $this->sendSystemMessage(
                $conversation,
                $inboundMessage,
                "Opcao invalida.\n\n" . $this->buildMenuMessage($conversation, $departments, (string) $settings['internal_service_menu_intro']),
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
            'metadata' => $this->clearInternalFlowMetadata($conversation->metadata ?? []),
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
                ['{department}' => $selectedDepartment->name]
            ),
            'internal_service.department_confirmed',
            'Confirmacao de departamento interno enviada ao contato.',
            ['source' => 'internal_service']
        );

        return true;
    }

    private function promptInternalDepartmentMenu(
        Conversation $conversation,
        ConversationMessage $inboundMessage,
        array $settings,
        StaffMember $staffMember
    ): bool {
        $departments = $this->internalDepartments($conversation);

        if ($departments->isEmpty()) {
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'internal_service.no_departments',
                'description' => 'Modulo interno ativo, mas sem departamentos configurados para atendimento interno.',
                'metadata' => [
                    'staff_member_id' => $staffMember->id,
                ],
            ]);

            return $this->promptExternalDepartmentMenu($conversation, $inboundMessage);
        }

        $this->sendSystemMessage(
            $conversation,
            $inboundMessage,
            $this->buildMenuMessage($conversation, $departments, (string) $settings['internal_service_menu_intro']),
            'internal_service.department_prompted',
            'Menu de departamentos internos enviado ao contato.',
            [
                'source' => 'internal_service',
                'staff_member_id' => $staffMember->id,
            ]
        );

        $conversation->forceFill([
            'metadata' => array_merge($this->clearInternalFlowMetadata($conversation->metadata ?? []), [
                'service_audience' => 'internal',
                'awaiting_internal_department_selection' => true,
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
        $departments = $conversation->organization->departments()
            ->where('is_active', true)
            ->where('is_internal_entry', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        if ($departments->isNotEmpty()) {
            return $departments;
        }

        return $this->publicDepartments($conversation);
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

        try {
            $response = $this->evolutionGoService->sendText(
                $conversation->whatsappInstance,
                (string) ($conversation->contact?->phone ?? $inboundMessage->contact_phone),
                $body
            );

            if (! $response['ok']) {
                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    'A Evolution Go retornou erro ao enviar mensagem do modulo interno.',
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

    private function normalizeChoice(string $body): ?string
    {
        $normalized = Str::lower(Str::ascii(trim($body)));

        return match ($normalized) {
            '1', 'interno', 'atendimento interno' => 'internal',
            '2', 'externo', 'atendimento externo' => 'external',
            default => null,
        };
    }

    private function normalizePhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    private function isAwaitingInternalFlow(Conversation $conversation): bool
    {
        return $this->isAwaitingInternalAudienceChoice($conversation)
            || $this->isAwaitingInternalRegistration($conversation)
            || $this->isAwaitingInternalDepartmentSelection($conversation);
    }

    private function isAwaitingInternalAudienceChoice(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_audience_choice'] ?? false);
    }

    private function isAwaitingInternalRegistration(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_registration'] ?? false);
    }

    private function isAwaitingInternalDepartmentSelection(Conversation $conversation): bool
    {
        return (bool) ($conversation->metadata['awaiting_internal_department_selection'] ?? false);
    }

    private function clearAudienceChoiceMetadata(array $metadata): array
    {
        unset($metadata['awaiting_internal_audience_choice']);

        return $metadata;
    }

    private function clearInternalFlowMetadata(array $metadata): array
    {
        unset(
            $metadata['awaiting_internal_audience_choice'],
            $metadata['awaiting_internal_registration'],
            $metadata['awaiting_internal_department_selection']
        );

        return $metadata;
    }
}
