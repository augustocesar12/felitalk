<?php

namespace App\Http\Controllers;

use App\Legacy\School\SchoolContactCompatibility;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Models\ConversationEvent;
use App\Models\ConversationFollow;
use App\Models\ConversationMessage;
use App\Models\CrmOpportunity;
use App\Models\CustomerCompany;
use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\Pipeline;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\AI\ConversationAiSummaryService;
use App\Services\Conversations\TimelineService;
use App\Services\Customers\ConversationCompanyResolver;
use App\Services\Customers\CustomerCompanyAccess;
use App\Services\Meetings\MeetingAccess;
use App\Services\Messaging\ConversationHandoffService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Notifications\DepartmentMailNotificationService;
use App\Services\Notifications\PortalNotificationService;
use App\Services\Onboarding\OnboardingManager;
use App\Services\Payments\SalesMenuService;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Templates\MessageTemplateService;
use App\Services\WhatsApp\AutomationSettingsService;
use App\Services\WhatsApp\BusinessHoursService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\ConversationService;
use App\Services\WhatsApp\ConversationSlaService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\MessageVariableService;
use App\Services\WhatsApp\TransferNotificationService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class ConversationController extends Controller
{
    public function __construct(
        private readonly BusinessHoursService $businessHoursService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly ConversationPermissionService $permissionService,
        private readonly DepartmentHierarchyService $departmentHierarchyService,
        private readonly ConversationService $conversationService,
        private readonly MessageService $messageService,
        private readonly OutboundIntentService $outboundIntents,
        private readonly EvolutionGoProvisioningService $evolutionGoProvisioningService,
        private readonly AutomationSettingsService $settingsService,
        private readonly MessageVariableService $messageVariableService,
        private readonly ConversationSlaService $conversationSlaService,
        private readonly TransferNotificationService $transferNotificationService,
        private readonly PortalNotificationService $portalNotificationService,
        private readonly DepartmentMailNotificationService $departmentMailNotificationService,
        private readonly MessageTemplateService $messageTemplateService,
        private readonly ConversationAiSummaryService $conversationAiSummaryService,
        private readonly SalesMenuService $salesMenuService,
        private readonly SchoolContactCompatibility $schoolCompatibility,
        private readonly TimelineService $timelineService,
        private readonly OnboardingManager $onboardingManager,
        private readonly ConversationCompanyResolver $companyResolver,
        private readonly CustomerCompanyAccess $customerCompanyAccess,
        private readonly ConversationHandoffService $conversationHandoff,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);

        if (! $organization) {
            return redirect('/')->with('error', 'Crie uma organizacao antes de acessar a central.');
        }

        $data = $this->buildIndexData($request, $organization);
        $data['metaAllowed'] = $data['canManageWhatsappOnboarding']
            && $this->onboardingManager->providerAllowed($organization, 'whatsapp_meta');
        $data['evolutionAllowed'] = $data['canManageWhatsappOnboarding']
            && $this->onboardingManager->providerAllowed($organization, 'evolution');

        return view('conversations.index', $data);
    }

    public function deleted(Request $request): View
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization && $request->user()?->organization_id === $organization->id
            && ! $request->user()->isViewer()
            && ! $request->attributes->has('platform_view'), 403);

        $validated = $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $search = trim($validated['search'] ?? '');
        $query = Conversation::onlyTrashed()
            ->with(['contact', 'currentDepartment', 'deletedBy'])
            ->where('organization_id', $organization->id);
        $this->applyDeletedContactSearch($query, $search);
        $conversations = $query
            ->orderByDesc('deleted_at')
            ->paginate(20)->withQueryString();
        $canRestore = $request->user()->hasGlobalManagementAccess();

        return view('conversations.deleted', compact('conversations', 'search', 'canRestore'));
    }

    public function restore(Request $request, int $conversation): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization && $request->user()?->hasGlobalManagementAccess()
            && ! $request->attributes->has('platform_view'), 403);

        $trashed = Conversation::onlyTrashed()
            ->where('organization_id', $organization->id)
            ->findOrFail($conversation);

        DB::transaction(function () use ($request, $trashed): void {
            $trashed->restore();
            $trashed->forceFill(['deleted_by' => null])->save();
            $trashed->events()->create([
                'organization_id' => $trashed->organization_id,
                'department_id' => $trashed->current_department_id,
                'user_id' => $request->user()->id,
                'event_type' => 'conversation.restored',
                'description' => 'Atendimento restaurado na central.',
            ]);
        });

        return redirect()->route('conversations.show', $trashed)
            ->with('success', 'Atendimento restaurado com sucesso.');
    }

    public function refresh(Request $request): JsonResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');

        $data = $this->buildIndexData($request, $organization);

        return response()->json([
            'stats_html' => view('conversations.partials.stats-cards', $data)->render(),
            'mine_html' => view('conversations.partials.my-conversations', $data)->render(),
            'list_html' => view('conversations.partials.conversation-list', $data)->render(),
            'refreshed_at' => now()->format('d/m/Y H:i:s'),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user() && ! $request->user()->isViewer(), 403);

        $validated = $request->validate([
            'whatsapp_instance_id' => ['required', Rule::exists('whatsapp_instances', 'id')->where('organization_id', $organization->id)],
            'department_id' => ['required', Rule::exists('departments', 'id')->where('organization_id', $organization->id)],
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('organization_id', $organization->id)],
            'customer_company_id' => ['nullable', Rule::exists('customer_companies', 'id')->where('organization_id', $organization->id)],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'body' => ['required', 'string', 'max:4000'],
        ]);

        if (filled($validated['contact_phone'] ?? null) && ! PhoneNumber::isValid((string) $validated['contact_phone'])) {
            throw ValidationException::withMessages([
                'contact_phone' => 'Informe um WhatsApp valido. Ex.: 11999999999, 5511999999999 ou +5511999999999.',
            ]);
        }

        $phone = PhoneNumber::normalize($validated['contact_phone'] ?? null);
        abort_unless(($validated['contact_id'] ?? null) || $phone, 422, 'Selecione um contato existente ou informe um numero de telefone.');
        abort_unless(($validated['contact_id'] ?? null) || filled($validated['contact_name'] ?? null), 422, 'Informe o nome do contato para iniciar uma nova conversa.');

        $visibleDepartmentIds = $this->departmentHierarchyService->visibleDepartmentIdsForUser(
            $request->user(),
            $organization->id
        );
        abort_unless(in_array((int) $validated['department_id'], $visibleDepartmentIds, true), 403);

        $instance = WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->findOrFail((int) $validated['whatsapp_instance_id']);
        $department = Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->findOrFail((int) $validated['department_id']);
        $contact = $this->resolveOutboundContact($organization->id, $validated, $phone);
        if (filled($validated['customer_company_id'] ?? null) && ! $request->user()->canCreateCustomerCompanies()) {
            abort(403);
        }
        $explicitCompany = filled($validated['customer_company_id'] ?? null)
            ? CustomerCompany::query()->where('organization_id', $organization->id)->findOrFail($validated['customer_company_id'])
            : null;
        if ($explicitCompany && ! $this->customerCompanyAccess->canView($request->user(), $explicitCompany)) {
            abort(403);
        }
        if ($explicitCompany && ! $explicitCompany->contacts()->where('contacts.id', $contact->id)->exists()) {
            throw ValidationException::withMessages([
                'customer_company_id' => 'A empresa escolhida não está vinculada ao contato selecionado.',
            ]);
        }

        $conversation = $this->conversationService->findOrCreateForOutgoingMessage(
            $contact,
            $instance,
            $department,
            $request->user(),
            $visibleDepartmentIds
        );
        $this->companyResolver->resolve(
            $conversation,
            (string) $validated['body'],
            $explicitCompany,
            $request->user(),
            $explicitCompany ? 'manual' : 'system',
        );

        $renderedBody = $this->messageVariableService->render((string) $validated['body'], $conversation, $request->user());
        $outboundBody = $this->formatOutboundBodyWithAttendantName($request, $conversation, $renderedBody);
        $message = $this->outboundIntents->createHumanText($conversation, $request->user(), $outboundBody);

        return $this->sendStartedConversationMessage($request, $conversation, $message);
    }

    public function show(Request $request, Conversation $conversation): View
    {
        abort_unless($this->permissionService->canView($request->user(), $conversation), 403);
        $embeddedGrant = $request->attributes->get('embed_grant');

        $visibleDepartmentIds = $this->departmentHierarchyService->visibleDepartmentIdsForUser(
            $request->user(),
            $conversation->organization_id
        );

        $conversation->load([
            'contact',
            'contact.tags',
            'requesterUser',
            'currentDepartment.businessHours',
            'currentDepartment.quickReplies',
            'assignedUser',
            'customerCompany.department',
            'customerCompany.responsibleUser',
            'customerCompany.contacts',
            'events.user',
            'events.fromDepartment',
            'events.toDepartment',
            'events.fromUser',
            'events.toUser',
        ]);
        if ($conversation->contact) {
            $this->schoolCompatibility->hydrate($conversation->contact);
        }

        $lastViewedInboundMessageId = $request->attributes->has('platform_view') ? null : $this->markInboundMessagesAsViewed($conversation);
        $visibleMessages = $this->departmentHierarchyService->visibleMessagesForConversation($conversation, $request->user());
        $request->validate(['message_id' => ['nullable', 'integer', 'min:1']]);
        if ($focusId = $request->integer('message_id')) {
            $focused = $this->departmentHierarchyService->visibleMessagesByIds($conversation, $request->user(), [$focusId]);
            abort_if($focused->isEmpty(), 404);
            $visibleMessages = $this->departmentHierarchyService->visibleMessagesBeforeId($conversation, $request->user(), $focusId + 1);
        }
        $visibleMessages->each(function (ConversationMessage $message) use ($request, $conversation) {
            $canManageMessage = $this->permissionService->canManageMessage($request->user(), $conversation, $message);
            $message->setAttribute('can_edit_from_panel', $canManageMessage && $message->canBeEditedFromPanel());
            $message->setAttribute('can_delete_from_panel', $canManageMessage && $message->canBeDeletedFromPanel());
        });
        $conversation->setRelation(
            'events',
            $conversation->events
                ->when(
                    ! $request->user()?->hasGlobalManagementAccess(),
                    fn ($events) => $events->filter(
                        fn ($event) => in_array($event->department_id, $visibleDepartmentIds, true)
                    )->values()
                )
        );
        $organization = $conversation->organization;
        $isInternalPortal = $conversation->origin === 'internal_portal';

        if ($isInternalPortal && ! $conversation->contact) {
            $conversation->setRelation('contact', $this->schoolCompatibility->hydrate(new Contact([
                'name' => $conversation->subject ?: 'Solicitacao interna',
                'phone' => $conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Solicitante interno'),
                'contact_type' => 'employee',
                'notes' => 'Solicitacao interna aberta pelo portal.',
            ])));
        }

        $sidebarUserId = (int) $request->user()->id;
        $conversationsQuery = Conversation::query()
            ->with(['contact', 'currentDepartment', 'assignedUser', 'requesterUser'])
            ->withExists(['follows as is_followed' => fn ($query) => $query->where('user_id', $sidebarUserId)])
            ->where('organization_id', $conversation->organization_id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
        $this->applyVisibility($conversationsQuery, $request);
        $conversations = $conversationsQuery->paginate(20, ['*'], 'conversation_page')->withQueryString();
        $conversationListInfinite = true;
        $sidebarStatsBase = Conversation::query()->where('organization_id', $conversation->organization_id);
        $this->applyVisibility($sidebarStatsBase, $request);
        $workspaceStats = [
            'all' => (clone $sidebarStatsBase)->count(),
            'unread' => (int) (clone $sidebarStatsBase)->sum('unread_count'),
            'mine' => (clone $sidebarStatsBase)->where('assigned_user_id', $sidebarUserId)->count(),
            'waiting' => (clone $sidebarStatsBase)->where('status', 'waiting')->count(),
            'followed' => (clone $sidebarStatsBase)->whereHas('follows', fn ($query) => $query->where('user_id', $sidebarUserId))->count(),
        ];

        $departments = Department::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
        $users = User::query()
            ->with('departments:id')
            ->where('organization_id', $conversation->organization_id)
            ->orderBy('name')
            ->get();
        $departmentTransferOptions = $this->buildDepartmentTransferOptions($departments, $conversation);
        $currentDepartmentUsers = $this->buildCurrentDepartmentUsers($users, $conversation->current_department_id, $conversation->assigned_user_id);
        $eventTimeline = $this->timelineService->forConversation($conversation);
        $meetingsEnabled = ! $embeddedGrant && app(MeetingAccess::class)->enabled($organization);
        $schedulingEnabled = ! $embeddedGrant
            && app(SchedulingAccess::class)->enabled($request->user(), $conversation);
        $conversationMeetings = $meetingsEnabled
            ? $conversation->meetings()->latest('id')->limit(10)->get()
            : collect();

        $isDepartmentOpen = $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment);
        $departmentHoursLabel = $this->businessHoursService->departmentHoursLabel($conversation->currentDepartment);
        $canAssign = $this->permissionService->canAssign($request->user(), $conversation);
        $canReply = $this->permissionService->canReply($request->user(), $conversation);
        $canEditContact = $isInternalPortal
            ? false
            : $this->permissionService->canEditContact($request->user(), $conversation);
        $canTransfer = $this->permissionService->canTransfer($request->user(), $conversation);
        $canClose = $this->permissionService->canClose($request->user(), $conversation);
        $canReopen = $this->permissionService->canReopen($request->user(), $conversation);
        $canDelete = $this->permissionService->canDelete($request->user(), $conversation);
        $canFollow = ! $embeddedGrant;
        $conversationFollow = $canFollow
            ? ConversationFollow::query()
                ->where('organization_id', $conversation->organization_id)
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $sidebarUserId)
                ->first()
            : null;
        if ($embeddedGrant) {
            $embeddedPermissions = $embeddedGrant->identity->application->permissions ?? [];
            $canReply = $canReply && in_array('reply', $embeddedPermissions, true);
            $canEditContact = false;
            $canAssign = $canAssign && in_array('manage', $embeddedPermissions, true);
            $canTransfer = $canTransfer && in_array('manage', $embeddedPermissions, true);
            $canClose = $canClose && in_array('manage', $embeddedPermissions, true);
            $canReopen = $canReopen && in_array('manage', $embeddedPermissions, true);
            $canDelete = false;
        }
        $messageVariables = $this->messageVariableService->catalog($conversation, $request->user());
        $manualMessageTemplates = MessageTemplate::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('channel', MessageTemplate::CHANNEL_WHATSAPP)
            ->where('is_active', true)
            ->where(function ($query) use ($conversation) {
                $query->whereNull('department_id')
                    ->orWhere('department_id', $conversation->current_department_id);
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (MessageTemplate $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'category' => $template->category ?: 'Geral',
                'body' => $this->messageTemplateService->renderText($template->body, $conversation, $request->user()),
            ])
            ->values();
        $attachmentAccept = $this->attachmentService->inputAcceptAttribute($conversation->whatsappInstance, ! $request->attributes->has('platform_view'));
        $attachmentBatchMaxFiles = $this->attachmentService->maximumBatchFiles();
        $attachmentBatchMaxBytes = $this->attachmentService->maximumBatchBytes();
        $legacyContactOptions = $this->schoolCompatibility->options($conversation->organization_id);
        $contactStudents = $legacyContactOptions['students'];
        $contactClassrooms = $legacyContactOptions['classrooms'];
        $contactTags = Tag::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $contactTypeOptions = $this->contactTypeOptions();
        $displayName = $conversation->origin === 'internal_portal'
            ? ($conversation->subject ?: 'Solicitacao interna')
            : ($conversation->contact?->name ?: 'Contato sem nome');
        $displaySubtitle = $conversation->origin === 'internal_portal'
            ? 'Solicitante: '.($conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Nao identificado')).' · '.$conversation->currentDepartment?->name
            : (($conversation->contact?->phone ?: '-').' · '.$conversation->currentDepartment?->name);
        $internalReferenceCode = $conversation->isInternalPortal()
            ? $conversation->internalReferenceCode()
            : null;
        $crmOpportunities = $request->user()->hasFeature('crm') && $conversation->contact?->exists
            ? CrmOpportunity::query()
                ->where('organization_id', $conversation->organization_id)
                ->where('contact_id', $conversation->contact_id)
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();
        $opportunityPipelines = $request->user()->hasFeature('opportunities')
            ? Pipeline::query()->where('organization_id', $conversation->organization_id)
                ->where('is_active', true)->with(['stages' => fn ($query) => $query->where('is_active', true)])->orderBy('sort_order')->get()
            : collect();
        $conversationOpportunities = $request->user()->hasFeature('opportunities')
            ? $conversation->opportunities()->with(['stage', 'owner'])->latest('id')->get()
            : collect();
        $conversationCompanyOptions = collect();
        $conversationCompanyCandidates = collect();
        if ($conversation->contact) {
            $optionsQuery = CustomerCompany::query()
                ->where('status', CustomerCompany::STATUS_ACTIVE)
                ->whereHas('contacts', fn (Builder $query) => $query->whereKey($conversation->contact_id));
            $this->customerCompanyAccess->applyVisibility($optionsQuery, $request->user());
            $conversationCompanyOptions = $optionsQuery->orderBy('legal_name')->get();

            $candidatesQuery = CustomerCompany::query()
                ->where('status', CustomerCompany::STATUS_ACTIVE)
                ->whereDoesntHave('contacts', fn (Builder $query) => $query->whereKey($conversation->contact_id));
            $this->customerCompanyAccess->applyVisibility($candidatesQuery, $request->user());
            $conversationCompanyCandidates = $candidatesQuery->orderBy('legal_name')->limit(200)->get();
        }
        $conversationCompanyContact = $conversation->customerCompany?->contacts
            ->firstWhere('id', $conversation->contact_id);
        $canChangeCompanyContext = $canEditContact;
        $canCreateCompanyFromConversation = $canEditContact && $request->user()->canCreateCustomerCompanies();

        return view('conversations.show', compact(
            'embeddedGrant',
            'conversation',
            'conversations',
            'departments',
            'users',
            'organization',
            'isDepartmentOpen',
            'departmentHoursLabel',
            'canAssign',
            'canReply',
            'canEditContact',
            'canTransfer',
            'canClose',
            'canReopen',
            'canDelete',
            'canFollow',
            'conversationFollow',
            'conversationListInfinite',
            'workspaceStats',
            'lastViewedInboundMessageId',
            'messageVariables',
            'manualMessageTemplates',
            'attachmentAccept',
            'attachmentBatchMaxFiles',
            'attachmentBatchMaxBytes',
            'visibleMessages',
            'departmentTransferOptions',
            'currentDepartmentUsers',
            'eventTimeline',
            'meetingsEnabled',
            'schedulingEnabled',
            'conversationMeetings',
            'contactStudents',
            'contactClassrooms',
            'contactTags',
            'contactTypeOptions',
            'displayName',
            'displaySubtitle',
            'isInternalPortal',
            'internalReferenceCode',
            'crmOpportunities',
            'opportunityPipelines',
            'conversationOpportunities',
            'conversationCompanyOptions',
            'conversationCompanyContact',
            'canChangeCompanyContext',
            'conversationCompanyCandidates',
            'canCreateCompanyFromConversation'
        ));
    }

    public function assign(Request $request, Conversation $conversation): RedirectResponse
    {
        $actor = $this->resolveActorUser($request, $conversation);

        $assignment = DB::transaction(function () use ($request, $conversation, $actor): array {
            /** @var Conversation $lockedConversation */
            $lockedConversation = Conversation::query()
                ->lockForUpdate()
                ->findOrFail($conversation->getKey());

            abort_unless($this->permissionService->canView($request->user(), $lockedConversation), 403);

            if ($lockedConversation->status === 'closed') {
                return ['status' => 'closed'];
            }

            if ($lockedConversation->assigned_user_id !== null) {
                if ($lockedConversation->assigned_user_id === $actor->id) {
                    return ['status' => 'already_assigned_to_actor'];
                }

                return [
                    'status' => 'already_assigned_to_other',
                    'assignee_name' => $lockedConversation->assignedUser()->value('name'),
                ];
            }

            abort_unless($this->permissionService->canAssign($request->user(), $lockedConversation), 403);

            $lockedConversation->forceFill([
                'assigned_user_id' => $actor->id,
                'assigned_at' => now(),
                'status' => 'open',
            ])->save();

            $assignmentEvent = $lockedConversation->events()->create([
                'organization_id' => $lockedConversation->organization_id,
                'department_id' => $lockedConversation->current_department_id,
                'user_id' => $actor->id,
                'event_type' => 'conversation.assigned',
                'description' => 'Atendimento assumido.',
                'to_user_id' => $actor->id,
            ]);

            $this->conversationHandoff->recordHumanTakeover(
                $lockedConversation,
                $actor,
                'manual_assignment',
                $assignmentEvent,
            );

            return ['status' => 'assigned'];
        });

        if (! $request->user() && in_array($assignment['status'], ['assigned', 'already_assigned_to_actor'], true)) {
            $request->session()->put('simulated_attendant_id', $actor->id);
        }

        if ($assignment['status'] === 'closed') {
            return redirect()
                ->route('conversations.show', $conversation)
                ->with('warning', 'Este atendimento já foi encerrado. A tela foi atualizada.');
        }

        if ($assignment['status'] === 'already_assigned_to_actor') {
            return redirect()
                ->route('conversations.show', $conversation)
                ->with('success', 'Este atendimento já está sob sua responsabilidade.');
        }

        if ($assignment['status'] === 'already_assigned_to_other') {
            $assigneeName = $assignment['assignee_name'] ?: 'outro atendente';

            return redirect()
                ->route('conversations.show', $conversation)
                ->with('warning', "Este atendimento já foi assumido por {$assigneeName}. A tela foi atualizada.");
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Atendimento assumido com sucesso.');
    }

    public function transferDepartment(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($this->permissionService->canTransfer($request->user(), $conversation), 403);

        $validated = $request->validate([
            'department_id' => [
                'required',
                Rule::exists('departments', 'id')
                    ->where('organization_id', $conversation->organization_id)
                    ->where('is_active', true),
            ],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $targetDepartment = Department::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('is_active', true)
            ->findOrFail($validated['department_id']);

        $fromDepartmentId = $conversation->current_department_id;
        $fromUserId = $conversation->assigned_user_id;

        $conversation->forceFill([
            'current_department_id' => $targetDepartment->id,
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $targetDepartment->id,
            'user_id' => $request->user()?->id,
            'event_type' => 'conversation.transferred_department',
            'description' => ($validated['reason'] ?? null) ?: 'Atendimento encaminhado para outro departamento.',
            'from_department_id' => $fromDepartmentId,
            'to_department_id' => $targetDepartment->id,
            'from_user_id' => $fromUserId,
            'to_user_id' => null,
        ]);

        $this->conversationAiSummaryService->refreshForConversation(
            $conversation->fresh(['contact', 'requesterUser', 'currentDepartment', 'messages.senderUser']),
            $request->user(),
            'department_transfer'
        );
        $this->appendAiTransferSummaryMessage(
            $conversation->fresh(['contact', 'currentDepartment']),
            'department',
            $targetDepartment->name
        );

        $this->transferNotificationService->notifyDepartmentTransfer(
            $conversation->fresh(['contact', 'whatsappInstance', 'organization']),
            $targetDepartment,
            $request->user(),
            $validated['reason'] ?? null
        );

        $this->notifyCustomerAboutDepartmentTransfer(
            $conversation->fresh(['contact', 'whatsappInstance', 'organization', 'currentDepartment']),
            $targetDepartment,
            $validated['reason'] ?? null
        );

        $this->salesMenuService->promptMenuIfEligible(
            $conversation->fresh(['currentDepartment.paymentProducts', 'contact', 'whatsappInstance']),
            null,
            true
        );

        $this->portalNotificationService->notifyUsers(
            $targetDepartment->users()->wherePivot('is_active', true)->where('users.is_active', true)->get(),
            'Atendimento encaminhado para seu departamento',
            ($conversation->contact?->name ?: $conversation->subject ?: 'Atendimento').' foi direcionado para '.$targetDepartment->name.'.',
            route('conversations.show', $conversation),
            'transferencia',
            'blue',
            [
                'conversation_id' => $conversation->id,
                'department_id' => $targetDepartment->id,
            ]
        );

        $this->departmentMailNotificationService->notifyTransferredInternalConversation(
            $conversation->fresh(['requesterUser']),
            $targetDepartment,
            $request->user(),
            $validated['reason'] ?? null
        );

        $conversation = $conversation->fresh();

        return redirect()
            ->route(
                $this->permissionService->canView($request->user(), $conversation)
                    ? 'conversations.show'
                    : 'conversations.index',
                $this->permissionService->canView($request->user(), $conversation) ? $conversation : []
            )
            ->with('success', 'Atendimento encaminhado para '.$targetDepartment->name.'.');
    }

    public function transferUser(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($this->permissionService->canTransfer($request->user(), $conversation), 403);

        $validated = $request->validate([
            'assigned_user_id' => [
                'required',
                Rule::exists('users', 'id')->where('organization_id', $conversation->organization_id),
            ],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $targetUser = User::query()
            ->where('organization_id', $conversation->organization_id)
            ->findOrFail($validated['assigned_user_id']);

        $isSelfTransfer = (int) $targetUser->id === (int) $request->user()?->id;

        if (! $isSelfTransfer) {
            $this->ensureUserBelongsToDepartment($targetUser->id, $conversation->current_department_id, $conversation->organization_id);
        }

        if ((int) $conversation->assigned_user_id === (int) $targetUser->id) {
            return redirect()
                ->route('conversations.show', $conversation)
                ->with('warning', $isSelfTransfer
                    ? 'Esse atendimento ja esta atribuido a voce.'
                    : 'Esse atendimento ja esta atribuido ao atendente selecionado.'
                );
        }

        $fromUserId = $conversation->assigned_user_id;

        $conversation->forceFill([
            'assigned_user_id' => $targetUser->id,
            'assigned_at' => now(),
            'status' => 'open',
        ])->save();

        $transferEvent = $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'conversation.transferred_user',
            'description' => ($validated['reason'] ?? null) ?: 'Atendimento transferido para outro atendente.',
            'from_department_id' => $conversation->current_department_id,
            'to_department_id' => $conversation->current_department_id,
            'from_user_id' => $fromUserId,
            'to_user_id' => $targetUser->id,
        ]);

        $this->conversationHandoff->recordHumanTakeover(
            $conversation,
            $targetUser,
            $fromUserId ? 'agent_transfer' : 'direct_user_assignment',
            $transferEvent,
        );

        $this->conversationAiSummaryService->refreshForConversation(
            $conversation->fresh(['contact', 'requesterUser', 'currentDepartment', 'messages.senderUser']),
            $request->user(),
            'user_transfer'
        );
        $this->appendAiTransferSummaryMessage(
            $conversation->fresh(['contact', 'currentDepartment']),
            'user',
            $targetUser->name
        );

        if (! $isSelfTransfer) {
            $this->transferNotificationService->notifyUserTransfer(
                $conversation->fresh(['contact', 'whatsappInstance', 'organization', 'currentDepartment']),
                $targetUser,
                $request->user(),
                $validated['reason'] ?? null
            );

            $this->portalNotificationService->notifyUsers(
                [$targetUser],
                'Atendimento transferido para voce',
                ($conversation->contact?->name ?: $conversation->subject ?: 'Atendimento').' foi atribuido diretamente a voce.',
                route('conversations.show', $conversation),
                'transferencia',
                'green',
                [
                    'conversation_id' => $conversation->id,
                    'department_id' => $conversation->current_department_id,
                ]
            );
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', $isSelfTransfer
                ? 'Atendimento atribuido a voce.'
                : 'Atendimento transferido para '.$targetUser->name.'.'
            );
    }

    public function close(Request $request, Conversation $conversation): RedirectResponse|JsonResponse
    {
        abort_unless($this->permissionService->canClose($request->user(), $conversation), 403);

        $conversation->loadMissing(['contact', 'whatsappInstance']);
        $snapshot = $this->conversationSlaService->snapshotForConversation(
            $conversation->loadMissing(['currentDepartment', 'assignedUser', 'messages', 'events'])
        );
        $metadata = $this->sanitizeMetadataForClosure($conversation->metadata ?? []);
        $metadata['sla_snapshot'] = $snapshot;

        $conversation->forceFill([
            'status' => 'closed',
            'closed_by' => $request->user()?->id,
            'closed_at' => now(),
            'metadata' => $metadata,
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'conversation.closed',
            'description' => 'Atendimento encerrado manualmente.',
        ]);

        $this->sendClosingMessage($conversation);

        if ($request->expectsJson()) {
            return response()->json(['data' => [
                'id' => $conversation->id,
                'status' => 'closed',
                'closed_at' => $conversation->closed_at?->toISOString(),
            ]]);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Atendimento encerrado com sucesso.');
    }

    public function reopen(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($this->permissionService->canReopen($request->user(), $conversation), 403);

        $conversation->forceFill([
            'status' => $conversation->assigned_user_id ? 'open' : 'waiting',
            'closed_by' => null,
            'closed_at' => null,
            'metadata' => $this->sanitizeMetadataForClosure($conversation->metadata ?? []),
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'conversation.reopened',
            'description' => 'Atendimento reaberto manualmente.',
        ]);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Atendimento reaberto com sucesso.');
    }

    public function destroy(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($this->permissionService->canDelete($request->user(), $conversation), 403);

        $organizationId = $conversation->organization_id;
        $conversationId = $conversation->id;

        DB::transaction(function () use ($request, $conversation): void {
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'user_id' => $request->user()->id,
                'event_type' => 'conversation.deleted',
                'description' => 'Atendimento excluido da central.',
            ]);

            $conversation->forceFill([
                'deleted_by' => $request->user()->id,
            ])->save();
            $conversation->delete();
        });

        return redirect()
            ->route('conversations.index')
            ->with('success', 'Atendimento excluido com sucesso. O historico foi preservado para auditoria.');
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return Organization::query()->orderBy('id')->first();
    }

    private function buildIndexData(Request $request, Organization $organization): array
    {
        $filter = $request->string('filter', 'all')->toString();
        $search = trim($request->string('search')->toString());
        $departmentId = $request->integer('department_id') ?: null;
        $currentAttendant = $this->resolveCurrentAttendant($request, $organization);

        $query = Conversation::query()
            ->with(['contact', 'currentDepartment.businessHours', 'assignedUser', 'requesterUser'])
            ->withExists(['follows as is_followed' => fn ($followQuery) => $followQuery->where('user_id', $request->user()->id)])
            ->where('organization_id', $organization->id)
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->orderByDesc('id');

        $this->applyVisibility($query, $request);

        if ($departmentId) {
            $query->where('current_department_id', $departmentId);
        }

        if (preg_match('/^#([1-9][0-9]{0,17})$/D', $search, $conversationId)) {
            $query->whereKey((int) $conversationId[1]);
        } elseif ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('last_message', 'like', "%{$search}%")
                    ->orWhereHas('contact', function ($contactQuery) use ($search) {
                        $contactQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        $deletedSearchResults = collect();
        if ($search !== '' && $request->user() && ! $request->user()->isViewer()
            && ! $request->attributes->has('platform_view')) {
            $deletedQuery = Conversation::onlyTrashed()
                ->with('contact')
                ->where('organization_id', $organization->id);
            $this->applyDeletedContactSearch($deletedQuery, $search);
            $deletedSearchResults = $deletedQuery->orderByDesc('deleted_at')->limit(5)->get();
        }

        if ($filter === 'mine') {
            $query->where('assigned_user_id', $currentAttendant?->id ?? 0);
        } elseif ($filter === 'unread') {
            $query->where('unread_count', '>', 0);
        } elseif (in_array($filter, ['waiting', 'open', 'closed'], true)) {
            $query->where('status', $filter);
        } elseif ($filter === 'internal') {
            $query->where('origin', 'internal_portal');
        } elseif ($filter === 'external') {
            $query->where('origin', '!=', 'internal_portal');
        } elseif ($filter === 'tickets') {
            $query->where('metadata->internal_request_type', 'ticket');
        } elseif ($filter === 'unassigned') {
            $query->whereNull('assigned_user_id')
                ->where('status', '!=', 'closed');
        } elseif ($filter === 'followed') {
            $query->whereHas('follows', fn ($followQuery) => $followQuery->where('user_id', $request->user()->id));
        }

        if ($filter === 'outside_hours') {
            $collection = $query->get()
                ->filter(fn (Conversation $conversation) => $conversation->currentDepartment
                    && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment))
                ->values();

            $page = LengthAwarePaginator::resolveCurrentPage();
            $perPage = 20;
            $conversations = new LengthAwarePaginator(
                $collection->forPage($page, $perPage)->values(),
                $collection->count(),
                $perPage,
                $page,
                [
                    'path' => $request->url(),
                    'query' => $request->query(),
                ]
            );
        } else {
            $conversations = $query->paginate(20)->withQueryString();
        }
        $conversations->setCollection(
            $this->annotateConversationActions($conversations->getCollection(), $request)
        );
        $myConversations = Conversation::query()
            ->with(['contact', 'currentDepartment', 'assignedUser', 'requesterUser'])
            ->where('organization_id', $organization->id)
            ->when($currentAttendant, fn ($q) => $q->where(function ($subQuery) use ($currentAttendant) {
                $subQuery->where('assigned_user_id', $currentAttendant->id)
                    ->orWhere('requester_user_id', $currentAttendant->id);
            }))
            ->when(! $currentAttendant, fn ($q) => $q->whereRaw('1 = 0'))
            ->where('status', '!=', 'closed')
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->orderByDesc('id')
            ->limit(5)
            ->get();
        $myConversations = $this->annotateConversationActions($myConversations, $request);
        $departments = Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $startConversationDepartmentIds = $request->user()
            ? $this->departmentHierarchyService->visibleDepartmentIdsForUser($request->user(), $organization->id)
            : $departments->pluck('id')->all();
        $startConversationDepartments = $departments
            ->whereIn('id', $startConversationDepartmentIds)
            ->values();
        $whatsappOnboardingInstance = WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('provider', 'evolution_go')
            ->latest('id')
            ->first();
        if (! $request->attributes->has('platform_view')) {
            $this->synchronizeWhatsappOnboardingStatus($organization, $whatsappOnboardingInstance);
        }
        $activeWhatsappInstances = WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->where('status', 'connected')
            ->orderBy('name')
            ->get();
        $whatsappOnboardingInstance?->refresh();
        $whatsappConnected = $activeWhatsappInstances->isNotEmpty();
        $canManageWhatsappOnboarding = (bool) $request->user()?->canManageWhatsappInstances();
        $startConversationContacts = Contact::query()
            ->with(['customerCompanies' => function ($query) use ($request): void {
                $query->where('customer_companies.status', CustomerCompany::STATUS_ACTIVE);
                $this->customerCompanyAccess->applyVisibility($query, $request->user());
                $query->orderBy('legal_name');
            }])
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $this->schoolCompatibility->hydrateMany($startConversationContacts);
        $canStartConversation = $request->user() && ! $request->user()->isViewer() && $activeWhatsappInstances->isNotEmpty() && $startConversationDepartments->isNotEmpty();
        $canSelectCompanyContext = (bool) $request->user()?->canCreateCustomerCompanies();
        if ($request->attributes->has('platform_view')) {
            $canStartConversation = false;
            $canManageWhatsappOnboarding = false;
        }

        $statsBaseQuery = Conversation::query()
            ->with(['currentDepartment.businessHours'])
            ->withExists(['follows as is_followed' => fn ($followQuery) => $followQuery->where('user_id', $request->user()->id)])
            ->where('organization_id', $organization->id);
        $this->applyVisibility($statsBaseQuery, $request);
        $statsCollection = $statsBaseQuery->get();

        $stats = [
            'all' => $statsCollection->count(),
            'waiting' => $statsCollection->where('status', 'waiting')->count(),
            'open' => $statsCollection->where('status', 'open')->count(),
            'closed' => $statsCollection->where('status', 'closed')->count(),
            'unread' => $statsCollection->sum('unread_count'),
            'mine' => $currentAttendant
                ? $statsCollection->filter(fn (Conversation $conversation) => $conversation->status !== 'closed'
                    && ($conversation->assigned_user_id === $currentAttendant->id || $conversation->requester_user_id === $currentAttendant->id))
                    ->count()
                : 0,
            'internal' => $statsCollection->where('origin', 'internal_portal')->count(),
            'tickets' => $statsCollection->filter(fn (Conversation $conversation) => $conversation->isInternalPortal() && $conversation->internalRequestType() === 'ticket')->count(),
            'unassigned' => $statsCollection->filter(fn (Conversation $conversation) => $conversation->status !== 'closed' && ! $conversation->assigned_user_id)->count(),
            'followed' => $statsCollection->filter(fn (Conversation $conversation) => (bool) $conversation->is_followed)->count(),
            'outside_hours' => $statsCollection->filter(fn (Conversation $conversation) => $conversation->currentDepartment
                && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment))->count(),
        ];

        $outsideHoursConversationIds = collect($conversations->items())
            ->filter(fn (Conversation $conversation) => $conversation->currentDepartment
                && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment))
            ->pluck('id')
            ->all();
        $realtimeOrganizationId = $organization->id;
        $realtimeCursor = (int) ConversationChange::query()
            ->where('organization_id', $organization->id)
            ->max('id');

        return compact(
            'conversations',
            'myConversations',
            'departments',
            'activeWhatsappInstances',
            'whatsappOnboardingInstance',
            'whatsappConnected',
            'canManageWhatsappOnboarding',
            'startConversationDepartments',
            'startConversationContacts',
            'canStartConversation',
            'canSelectCompanyContext',
            'filter',
            'search',
            'deletedSearchResults',
            'departmentId',
            'stats',
            'currentAttendant',
            'outsideHoursConversationIds',
            'realtimeOrganizationId',
            'realtimeCursor'
        );
    }

    private function applyDeletedContactSearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        if (preg_match('/^#([1-9][0-9]{0,17})$/D', $search, $conversationId)) {
            $query->whereKey((int) $conversationId[1]);

            return;
        }

        $query->where(function (Builder $matches) use ($search): void {
            $matches->where('subject', 'like', "%{$search}%")
                ->orWhereHas('contact', function (Builder $contact) use ($search): void {
                    $contact->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
        });
    }

    private function synchronizeWhatsappOnboardingStatus(
        Organization $organization,
        ?WhatsappInstance $instance,
    ): void {
        if (
            ! $instance
            || ! $instance->is_active
            || $instance->status === 'connected'
            || blank($instance->remote_instance_id)
            || blank($instance->api_key)
        ) {
            return;
        }

        try {
            $remoteStatus = $this->evolutionGoProvisioningService->status($instance);

            if (! $remoteStatus['connected']) {
                return;
            }

            $instance->forceFill([
                'status' => 'connected',
                'last_connected_at' => now(),
                'pairing_expires_at' => null,
                'provisioning_error' => null,
            ])->save();

            $settings = $organization->settings ?? [];
            $settings['onboarding_status'] = 'completed';
            $settings['onboarding_updated_at'] = now()->toIso8601String();
            $organization->forceFill(['settings' => $settings])->save();
        } catch (Throwable $exception) {
            Log::debug('WhatsApp onboarding status could not be synchronized while opening the central.', [
                'organization_id' => $organization->id,
                'whatsapp_instance_id' => $instance->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function markInboundMessagesAsViewed(Conversation $conversation): ?int
    {
        $lastInboundMessage = $conversation->messages
            ->where('direction', 'inbound')
            ->sortByDesc('id')
            ->first();

        if (! $lastInboundMessage) {
            return null;
        }

        $conversation->messages()
            ->where('direction', 'inbound')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $conversation->forceFill([
            'unread_count' => 0,
        ])->save();

        return $lastInboundMessage->id;
    }

    private function resolveCurrentAttendant(Request $request, Organization $organization): ?User
    {
        if ($request->user()?->organization_id === $organization->id) {
            return $request->user();
        }

        $simulatedAttendantId = $request->session()->get('simulated_attendant_id');

        if (! $simulatedAttendantId) {
            return null;
        }

        return User::query()
            ->where('organization_id', $organization->id)
            ->find($simulatedAttendantId);
    }

    /**
     * @param  array{contact_id?:mixed,contact_name?:mixed}  $validated
     */
    private function resolveOutboundContact(int $organizationId, array $validated, ?string $normalizedPhone): Contact
    {
        if (filled($validated['contact_id'] ?? null)) {
            return Contact::query()
                ->where('organization_id', $organizationId)
                ->findOrFail((int) $validated['contact_id']);
        }

        $contact = Contact::query()->firstOrNew([
            'organization_id' => $organizationId,
            'phone' => $normalizedPhone,
        ]);

        if (! $contact->exists || blank($contact->name)) {
            $contact->name = trim((string) ($validated['contact_name'] ?? $normalizedPhone));
        }

        if (! $contact->exists) {
            $contact->contact_type = 'unknown';
            $contact->is_active = true;
        }

        $contact->save();

        return $contact->fresh();
    }

    private function applyVisibility($query, Request $request): void
    {
        $user = $request->user();

        if (! $user) {
            return;
        }

        $this->permissionService->applyVisibility($query, $user);
    }

    private function sendStartedConversationMessage(
        Request $request,
        Conversation $conversation,
        ConversationMessage $message
    ): RedirectResponse {
        if ($this->shouldSendRealMessage($conversation)) {
            try {
                $this->outboundIntents->request($message);
                $message->refresh();

                if ($message->status === 'failed') {

                    $conversation->events()->create([
                        'organization_id' => $conversation->organization_id,
                        'department_id' => $conversation->current_department_id,
                        'user_id' => $request->user()?->id,
                        'event_type' => 'message.failed',
                        'description' => 'Falha ao iniciar a conversa pelo painel.',
                        'metadata' => [
                            'message_id' => $message->id,
                            'source' => 'panel_outbound_start',
                        ],
                    ]);

                    return redirect()
                        ->route('conversations.show', $conversation)
                        ->with('error', 'A conversa foi criada, mas a primeira mensagem nao foi enviada pelo WhatsApp. Confira a instancia e tente novamente.');
                }

            } catch (Throwable $exception) {
                Log::warning('Outbound conversation start failed.', [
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

                $conversation->events()->create([
                    'organization_id' => $conversation->organization_id,
                    'department_id' => $conversation->current_department_id,
                    'user_id' => $request->user()?->id,
                    'event_type' => 'message.failed',
                    'description' => 'Falha inesperada ao iniciar a conversa pelo painel.',
                    'metadata' => [
                        'message_id' => $message->id,
                        'source' => 'panel_outbound_start',
                    ],
                ]);

                return redirect()
                    ->route('conversations.show', $conversation)
                    ->with('error', 'A conversa foi criada, mas a primeira mensagem nao pode ser enviada agora.');
            }
        } else {
            $this->messageService->markAsSentSimulated($message);
        }

        $this->updateConversationAfterOutboundMessage($conversation, $message);
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => $message->status === 'sent' ? 'message.sent' : 'message.send_requested',
            'description' => $message->status === 'sent'
                ? 'Primeira mensagem enviada na conversa iniciada pelo painel.'
                : 'Envio da primeira mensagem solicitado pelo painel.',
            'metadata' => [
                'message_id' => $message->id,
                'source' => 'panel_outbound_start',
            ],
        ]);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Conversa iniciada com sucesso.');
    }

    private function ensureUserBelongsToDepartment(int $userId, int $departmentId, int $organizationId): void
    {
        $departmentExists = Department::query()
            ->where('organization_id', $organizationId)
            ->where('id', $departmentId)
            ->exists();

        abort_unless($departmentExists, 422, 'Departamento invalido para esta organizacao.');

        $belongs = DB::table('department_user')
            ->where('organization_id', $organizationId)
            ->where('department_id', $departmentId)
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->exists();

        abort_unless($belongs, 422, 'O atendente selecionado nao pertence ao departamento informado.');
    }

    private function resolveActorUser(Request $request, Conversation $conversation): User
    {
        if ($request->user()) {
            return $request->user();
        }

        $userId = DB::table('department_user')
            ->where('organization_id', $conversation->organization_id)
            ->where('department_id', $conversation->current_department_id)
            ->where('is_active', true)
            ->orderBy('id')
            ->value('user_id');

        $user = $userId
            ? User::query()->where('organization_id', $conversation->organization_id)->find($userId)
            : User::query()->where('organization_id', $conversation->organization_id)->orderBy('id')->first();

        abort_unless($user, 422, 'Crie um atendente para assumir este atendimento.');

        return $user;
    }

    /**
     * @param  Collection<int, Conversation>  $conversations
     * @return Collection<int, Conversation>
     */
    private function annotateConversationActions(Collection $conversations, Request $request): Collection
    {
        return $conversations->map(function (Conversation $conversation) use ($request) {
            $conversation->setAttribute('can_assign', $this->permissionService->canAssign($request->user(), $conversation));
            $conversation->setAttribute('can_close', $this->permissionService->canClose($request->user(), $conversation));
            $conversation->setAttribute('can_delete', $this->permissionService->canDelete($request->user(), $conversation));

            return $conversation;
        });
    }

    private function updateConversationAfterOutboundMessage(Conversation $conversation, ConversationMessage $message): void
    {
        $conversation->forceFill([
            'last_message' => $message->body,
            'last_message_at' => now(),
            'status' => $conversation->status === 'waiting' ? 'open' : $conversation->status,
            'first_response_at' => $conversation->first_response_at ?: now(),
        ])->save();
    }

    private function formatOutboundBodyWithAttendantName(Request $request, Conversation $conversation, string $body): string
    {
        $conversation->loadMissing('currentDepartment');
        $user = $request->user();
        $attendantName = trim((string) ($user?->name ?? 'Atendente'));
        $departmentName = trim((string) ($conversation->currentDepartment?->name ?? ''));
        $shouldShowAttendantName = $user?->show_attendant_name_on_messages;

        if ($shouldShowAttendantName === null) {
            $shouldShowAttendantName = (bool) ($conversation->currentDepartment?->show_attendant_name_on_messages ?? true);
        }

        $label = $shouldShowAttendantName
            ? ($departmentName !== '' ? $attendantName.' - '.$departmentName : $attendantName)
            : $departmentName;

        return $label === ''
            ? trim($body)
            : sprintf('*%s* - %s', $label, trim($body));
    }

    private function sendClosingMessage(Conversation $conversation): void
    {
        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if (! $settings['closing_message_enabled']) {
            return;
        }

        $body = $this->settingsService->renderTemplate((string) $settings['closing_message'], $conversation);

        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::System,
            OutboundMessagePurpose::Status,
            [
                'source' => 'conversation_closure',
                'human_precedence_exempt' => true,
            ],
        );

        if (! $this->shouldSendRealMessage($conversation)) {
            $this->messageService->markAsSentSimulated($message);
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => 'conversation.closed_message.sent',
                'description' => 'Mensagem de encerramento registrada em modo simulado.',
                'metadata' => [
                    'message_id' => $message->id,
                    'simulated' => true,
                ],
            ]);

            return;
        }

        try {
            $this->outboundIntents->request($message);
            $message->refresh();
            if ($message->status === 'failed') {
                $conversation->events()->create([
                    'organization_id' => $conversation->organization_id,
                    'department_id' => $message->department_id ?? $conversation->current_department_id,
                    'event_type' => 'conversation.closed_message.failed',
                    'description' => 'Falha ao enviar mensagem automatica de encerramento.',
                    'metadata' => [
                        'message_id' => $message->id,
                    ],
                ]);

                return;
            }

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => $message->status === 'sent'
                    ? 'conversation.closed_message.sent'
                    : 'conversation.closed_message.send_requested',
                'description' => $message->status === 'sent'
                    ? 'Mensagem automatica de encerramento enviada ao cliente.'
                    : 'Envio da mensagem automatica de encerramento solicitado.',
                'metadata' => [
                    'message_id' => $message->id,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Conversation closing message failed.', [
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

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => 'conversation.closed_message.failed',
                'description' => 'Falha inesperada ao enviar mensagem automatica de encerramento.',
                'metadata' => [
                    'message_id' => $message->id,
                ],
            ]);
        }
    }

    private function shouldSendRealMessage(Conversation $conversation): bool
    {
        $instance = $conversation->whatsappInstance;

        if (! $instance) {
            return false;
        }

        return $instance->canSendOutboundMessages();
    }

    private function sanitizeMetadataForClosure(array $metadata): array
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
            $metadata['reopened_after_close_at'],
            $metadata['internal_shortcut_triggered_at'],
            $metadata['awaiting_sales_menu_choice'],
            $metadata['sales_menu_prompted_at'],
            $metadata['sales_menu_handoff_to_human'],
            $metadata['payment_flow_active'],
            $metadata['payment_flow_step'],
            $metadata['payment_flow_started_by_user_id'],
            $metadata['payment_flow_started_at'],
            $metadata['payment_flow_department_id'],
            $metadata['payment_flow_data']
        );

        return $metadata;
    }

    private function notifyCustomerAboutDepartmentTransfer(Conversation $conversation, Department $targetDepartment, ?string $reason = null): void
    {
        if (blank($conversation->contact?->phone)) {
            return;
        }

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if (! ($settings['customer_department_transfer_notification_enabled'] ?? false)) {
            return;
        }

        $body = $this->settingsService->renderTemplate(
            (string) ($settings['customer_department_transfer_notification_message'] ?? ''),
            $conversation,
            [
                'department' => $targetDepartment->name,
            ]
        );

        if (filled($reason)) {
            $body .= "\nMotivo: ".trim((string) $reason);
        }

        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::System,
            OutboundMessagePurpose::Routing,
            [
                'source' => 'customer_department_transfer_notification',
                'target_department_id' => $targetDepartment->id,
            ],
        );

        if ($this->shouldSendRealAutomatedMessage($conversation)) {
            try {
                $this->outboundIntents->request($message);
                $message->refresh();
                if ($message->status === 'failed') {
                    $this->registerCustomerTransferNotificationEvent(
                        $conversation,
                        'conversation.customer_transfer_notification_failed',
                        'Falha ao enviar aviso de transferencia de departamento ao cliente.',
                        $message->id
                    );

                    return;
                }

                $this->updateConversationAfterAutomatedOutboundMessage($conversation, $message);
                $this->registerCustomerTransferNotificationEvent(
                    $conversation,
                    $message->status === 'sent'
                        ? 'conversation.customer_transfer_notified'
                        : 'conversation.customer_transfer_notification_requested',
                    $message->status === 'sent'
                        ? 'Aviso de transferencia de departamento enviado ao cliente.'
                        : 'Envio do aviso de transferencia de departamento solicitado.',
                    $message->id
                );

                return;
            } catch (Throwable $exception) {
                Log::warning('Customer department transfer notification failed.', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $this->messageService->markAsFailed(
                    $message,
                    [
                        'reason' => 'canonical_outbound_pipeline_failed',
                        'exception' => $exception::class,
                    ]
                );

                $this->registerCustomerTransferNotificationEvent(
                    $conversation,
                    'conversation.customer_transfer_notification_failed',
                    'Falha inesperada ao enviar aviso de transferencia de departamento ao cliente.',
                    $message->id
                );

                return;
            }
        }

        $this->messageService->markAsSentSimulated($message);
        $this->updateConversationAfterAutomatedOutboundMessage($conversation, $message);
        $this->registerCustomerTransferNotificationEvent(
            $conversation,
            'conversation.customer_transfer_notified',
            'Aviso de transferencia de departamento registrado em modo simulado para o cliente.',
            $message->id
        );
    }

    private function appendAiTransferSummaryMessage(Conversation $conversation, string $scope, ?string $targetName = null): void
    {
        $summary = trim((string) ($conversation->ai_summary ?? ''));
        if ($summary === '') {
            return;
        }

        $headline = $scope === 'department'
            ? 'Resumo da transferencia para o departamento '.($targetName ?: 'de destino')
            : 'Resumo da transferencia para o atendente '.($targetName ?: 'de destino');

        $lines = [
            $headline.':',
            $summary,
        ];

        $lines[] = '';
        $lines[] = 'Mensagem interna do sistema. Nao enviada ao cliente.';

        $message = $this->outboundIntents->createSystemText(
            $conversation,
            implode("\n", $lines),
            OutboundMessageSource::System,
            OutboundMessagePurpose::Notification,
            [
                'source' => 'ai_transfer_summary',
                'transfer_scope' => $scope,
                'transfer_target' => $targetName,
            ]
        );

        $this->messageService->markAsSentSimulated($message);
    }

    private function shouldSendRealAutomatedMessage(Conversation $conversation): bool
    {
        $instance = $conversation->whatsappInstance;

        if (! $instance || blank($conversation->contact?->phone)) {
            return false;
        }

        return $instance->canSendOutboundMessages();
    }

    private function updateConversationAfterAutomatedOutboundMessage(Conversation $conversation, ConversationMessage $message): void
    {
        $conversation->forceFill([
            'last_message' => $message->body,
            'last_message_at' => now(),
            'first_response_at' => $conversation->first_response_at ?: now(),
        ])->save();
    }

    private function registerCustomerTransferNotificationEvent(
        Conversation $conversation,
        string $eventType,
        string $description,
        int $messageId
    ): void {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'event_type' => $eventType,
            'description' => $description,
            'metadata' => [
                'message_id' => $messageId,
            ],
        ]);
    }

    /**
     * @param  Collection<int, Department>  $departments
     * @return Collection<int, array{id:int,label:string,description:string,is_current:bool}>
     */
    private function buildDepartmentTransferOptions(Collection $departments, Conversation $conversation): Collection
    {
        $byParent = $departments
            ->sortBy([
                ['sort_order', 'asc'],
                ['name', 'asc'],
            ])
            ->groupBy('parent_department_id');

        $visited = [];
        $walk = function ($parentId, int $depth) use (&$walk, $byParent, $conversation, &$visited): Collection {
            return collect($byParent->get($parentId, []))
                ->flatMap(function (Department $department) use (&$walk, $depth, $conversation, &$visited) {
                    if (isset($visited[$department->id])) {
                        return collect();
                    }
                    $visited[$department->id] = true;
                    $prefix = $depth > 0 ? str_repeat('— ', $depth) : '';
                    $descriptionParts = array_filter([
                        $department->hierarchy_name,
                        $department->is_public_entry ? 'entrada direta' : 'interno',
                    ]);

                    return collect([[
                        'id' => $department->id,
                        'label' => $prefix.$department->name,
                        'description' => implode(' · ', $descriptionParts),
                        'is_current' => $department->id === $conversation->current_department_id,
                    ]])->merge($walk($department->id, $depth + 1));
                });
        };

        $options = $walk(null, 0);
        foreach ($departments as $department) {
            if (! isset($visited[$department->id])) {
                $options = $options->merge($walk($department->parent_department_id, 0));
            }
        }

        return $options;
    }

    /**
     * @param  Collection<int, User>  $users
     * @return Collection<int, array{id:int,label:string,meta:string,is_current:bool}>
     */
    private function buildCurrentDepartmentUsers(Collection $users, int $departmentId, ?int $assignedUserId): Collection
    {
        return $users
            ->filter(fn (User $user) => $user->departments->contains('id', $departmentId))
            ->map(function (User $user) use ($departmentId, $assignedUserId) {
                $membership = $user->departments->firstWhere('id', $departmentId)?->pivot;
                $role = (string) ($membership->role ?? $user->role);
                $jobTitle = trim((string) ($membership->job_title ?? ''));
                $level = $membership?->hierarchy_level;

                $metaParts = array_filter([
                    $jobTitle,
                    $role !== '' ? 'perfil '.User::roleLabel($role) : null,
                    is_numeric($level) ? 'nivel '.$level : null,
                ]);

                return [
                    'id' => $user->id,
                    'label' => $user->name,
                    'meta' => implode(' · ', $metaParts),
                    'is_current' => $user->id === $assignedUserId,
                ];
            })
            ->sortBy([
                fn (array $user) => $user['is_current'] ? 0 : 1,
                fn (array $user) => $user['label'],
            ])
            ->values();
    }

    /**
     * @param  Collection<int, ConversationEvent>  $events
     * @return Collection<int, array<string, mixed>>
     */
    private function buildEventTimeline(Collection $events): Collection
    {
        $titleMap = [
            'conversation.created' => 'Atendimento iniciado',
            'conversation.assigned' => 'Atendimento assumido',
            'conversation.transferred_department' => 'Transferencia de departamento',
            'conversation.transferred_user' => 'Transferencia de atendente',
            'conversation.closed' => 'Atendimento encerrado',
            'conversation.reopened' => 'Retorno para nova triagem',
            'conversation.department_selected' => 'Departamento escolhido pelo cliente',
            'conversation.internal_created' => 'Solicitacao interna criada',
            'conversation.auto_routed_department' => 'Encaminhamento automatico',
            'message.received' => 'Mensagem recebida',
            'message.sent' => 'Mensagem enviada',
            'message.edited' => 'Mensagem ajustada no painel',
            'message.deleted' => 'Mensagem removida do painel',
            'message.failed' => 'Falha no envio',
            'auto_reply.sent' => 'Saudacao automatica enviada',
            'auto_reply.failed' => 'Falha na saudacao automatica',
            'department_selection.prompted' => 'Menu de departamentos enviado',
            'department_selection.confirmed' => 'Departamento confirmado',
            'department_selection.invalid' => 'Opcao invalida no menu',
            'department_selection.skipped_disabled' => 'Reabertura sem menu',
            'department_selection.skipped_no_public_departments' => 'Reabertura sem departamentos publicos',
            'conversation.closed_message.sent' => 'Mensagem de encerramento enviada',
            'conversation.closed_message.failed' => 'Falha na mensagem de encerramento',
        ];

        $toneMap = [
            'conversation.transferred_department' => 'blue',
            'conversation.transferred_user' => 'blue',
            'conversation.reopened' => 'yellow',
            'conversation.closed' => 'gray',
            'message.failed' => 'red',
            'auto_reply.failed' => 'red',
            'conversation.closed_message.failed' => 'red',
            'conversation.department_selected' => 'green',
            'conversation.assigned' => 'green',
            'message.received' => 'green',
        ];

        return $events
            ->sortByDesc('created_at')
            ->values()
            ->map(function ($event) use ($titleMap, $toneMap) {
                $departments = [];

                if ($event->fromDepartment?->name || $event->toDepartment?->name) {
                    $from = $event->fromDepartment?->name ?: 'Origem';
                    $to = $event->toDepartment?->name ?: 'Destino';
                    $departments[] = $from === $to ? $to : $from.' -> '.$to;
                } elseif ($event->department?->name) {
                    $departments[] = $event->department->name;
                }

                $users = [];
                if ($event->fromUser?->name || $event->toUser?->name) {
                    $fromUser = $event->fromUser?->name ?: 'Fila';
                    $toUser = $event->toUser?->name ?: 'Fila';
                    $users[] = $fromUser === $toUser ? $toUser : $fromUser.' -> '.$toUser;
                } elseif ($event->user?->name) {
                    $users[] = $event->user->name;
                }

                return [
                    'title' => $titleMap[$event->event_type] ?? $event->event_type,
                    'description' => $event->description,
                    'event_type' => $event->event_type,
                    'tone' => $toneMap[$event->event_type] ?? 'gray',
                    'created_at' => $event->created_at,
                    'department_context' => implode(' · ', array_filter($departments)),
                    'user_context' => implode(' · ', array_filter($users)),
                ];
            });
    }

    /**
     * @return array<string, string>
     */
    private function contactTypeOptions(): array
    {
        return [
            'unknown' => 'Nao definido',
            'student' => 'Aluno',
            'parent' => 'Responsavel',
            'candidate' => 'Candidato',
            'prospect' => 'Lead / interessado',
            'supplier' => 'Fornecedor',
            'employee' => 'Colaborador',
            'community' => 'Comunidade',
        ];
    }
}
