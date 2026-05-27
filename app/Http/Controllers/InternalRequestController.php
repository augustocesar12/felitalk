<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Services\Notifications\PortalNotificationService;
use App\Services\Notifications\DepartmentMailNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InternalRequestController extends Controller
{
    public function __construct(
        private readonly PortalNotificationService $portalNotificationService,
        private readonly DepartmentMailNotificationService $departmentMailNotificationService,
    ) {
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user() && ! $request->user()->isViewer(), 403);

        return view('internal-requests.form', [
            'departments' => Department::query()
                ->where('organization_id', $organization->id)
                ->where('is_active', true)
                ->where(function ($query) {
                    $query
                        ->where('is_internal_entry', true)
                        ->orWhere('is_ticket_department', true);
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user() && ! $request->user()->isViewer(), 403);

        $validated = $request->validate([
            'department_id' => [
                'required',
                Rule::exists('departments', 'id')
                    ->where('organization_id', $organization->id)
                    ->where('is_active', true),
            ],
            'request_type' => ['required', Rule::in(['request', 'ticket'])],
            'subject' => ['required', 'string', 'max:255'],
            'priority' => ['required', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'body' => ['required', 'string', 'max:4000'],
            'ticket_location' => ['nullable', 'string', 'max:255'],
            'ticket_equipment' => ['nullable', 'string', 'max:255'],
        ]);

        $destinationDepartment = Department::query()
            ->where('organization_id', $organization->id)
            ->where('id', $validated['department_id'])
            ->where('is_active', true)
            ->firstOrFail();

        if ($validated['request_type'] === 'ticket' && ! $destinationDepartment->is_ticket_department) {
            return back()
                ->withErrors(['department_id' => 'O departamento informado nao esta habilitado para chamados.'])
                ->withInput();
        }

        if ($validated['request_type'] === 'request' && ! $destinationDepartment->is_internal_entry) {
            return back()
                ->withErrors(['department_id' => 'O departamento informado nao esta habilitado para solicitacoes internas.'])
                ->withInput();
        }

        if ($validated['request_type'] === 'ticket' && blank($validated['ticket_location'] ?? null)) {
            return back()
                ->withErrors(['ticket_location' => 'Informe o ambiente, sala ou local do chamado.'])
                ->withInput();
        }

        $conversation = DB::transaction(function () use ($request, $organization, $validated) {
            $ticketLocation = trim((string) ($validated['ticket_location'] ?? ''));
            $ticketEquipment = trim((string) ($validated['ticket_equipment'] ?? ''));

            $conversation = Conversation::query()->create([
                'organization_id' => $organization->id,
                'whatsapp_instance_id' => null,
                'contact_id' => null,
                'requester_user_id' => $request->user()->id,
                'current_department_id' => (int) $validated['department_id'],
                'status' => 'waiting',
                'priority' => $validated['priority'],
                'subject' => $validated['subject'],
                'origin' => 'internal_portal',
                'last_message' => $validated['body'],
                'last_message_at' => now(),
                'unread_count' => 1,
                'metadata' => [
                    'channel' => 'internal_portal',
                    'internal_request_type' => $validated['request_type'],
                    'requester_name' => $request->user()->name,
                    'requester_phone' => $request->user()->phone,
                    'internal_ticket_location' => $validated['request_type'] === 'ticket' ? $ticketLocation : null,
                    'internal_ticket_equipment' => $validated['request_type'] === 'ticket' && $ticketEquipment !== '' ? $ticketEquipment : null,
                    'internal_ticket_details' => $validated['request_type'] === 'ticket' ? trim($validated['body']) : null,
                    'internal_ticket_opened_at' => $validated['request_type'] === 'ticket' ? now()->toISOString() : null,
                    'internal_ticket_opened_via' => $validated['request_type'] === 'ticket' ? 'internal_portal' : null,
                ],
            ]);

            ConversationMessage::query()->create([
                'organization_id' => $organization->id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => null,
                'direction' => 'inbound',
                'sender_type' => 'requester',
                'sender_user_id' => $request->user()->id,
                'message_type' => 'text',
                'body' => trim($validated['body']),
                'status' => 'received',
                'payload' => [
                    'source' => 'internal_portal',
                ],
                'received_at' => now(),
            ]);

            $conversation->events()->create([
                'organization_id' => $organization->id,
                'department_id' => $conversation->current_department_id,
                'user_id' => $request->user()->id,
                'event_type' => 'conversation.internal_created',
                'description' => $validated['request_type'] === 'ticket'
                    ? 'Chamado interno criado pelo portal.'
                    : 'Solicitação interna criada pelo portal.',
                'to_department_id' => $conversation->current_department_id,
            ]);

            return $conversation;
        });

        $recipients = $destinationDepartment->users()
            ->wherePivot('is_active', true)
            ->where('users.is_active', true)
            ->get();

        $this->portalNotificationService->notifyUsers(
            $recipients,
            $validated['request_type'] === 'ticket' ? 'Novo chamado interno' : 'Nova solicitacao interna',
            $validated['subject'] . ' foi direcionado para ' . $destinationDepartment->name . '.',
            route('conversations.show', $conversation),
            $validated['request_type'] === 'ticket' ? 'chamado' : 'solicitacao',
            $validated['request_type'] === 'ticket' ? 'yellow' : 'blue',
            [
                'conversation_id' => $conversation->id,
                'department_id' => $destinationDepartment->id,
            ]
        );

        $this->departmentMailNotificationService->notifyNewInternalConversation(
            $conversation->fresh(['requesterUser']),
            $destinationDepartment,
            $request->user()
        );

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', $validated['request_type'] === 'ticket'
                ? 'Chamado interno aberto com sucesso.'
                : 'Solicitação interna aberta com sucesso.');
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return Organization::query()->orderBy('id')->first();
    }
}
