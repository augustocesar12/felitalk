<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Organization;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class TicketController extends Controller
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessageService $messageService,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);

        $query = $this->ticketQuery($request, $organization);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('department_id')) {
            $query->where('current_department_id', $request->integer('department_id'));
        }

        $tickets = $query->get();
        $statusOptions = Conversation::ticketStatusOptions();
        $departments = Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->where('is_ticket_department', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $summary = [
            'total' => $tickets->count(),
            'open' => $tickets->whereIn('status', ['waiting', 'analysis', 'open', 'paused'])->count(),
            'resolved' => $tickets->where('status', 'resolved')->count(),
            'canceled' => $tickets->where('status', 'canceled')->count(),
            'high_priority' => $tickets->whereIn('priority', ['high', 'urgent'])->count(),
        ];

        return view('tickets.index', compact('tickets', 'statusOptions', 'departments', 'summary'));
    }

    public function show(Request $request, Conversation $ticket): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);
        abort_unless($this->canAccessTicket($request, $ticket, $organization), 403);

        $ticket->load([
            'currentDepartment',
            'assignedUser',
            'requesterUser',
            'contact',
            'messages.senderUser',
            'events.user',
        ]);

        $inventoryModuleReady = $this->inventoryTablesExist();
        $inventoryItems = collect();

        if ($inventoryModuleReady) {
            $ticket->setRelation('inventoryMovements', InventoryMovement::query()
                ->with(['item', 'user'])
                ->where('organization_id', $organization->id)
                ->where('conversation_id', $ticket->id)
                ->get());

            $inventoryItems = InventoryItem::query()
                ->where('organization_id', $organization->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
        } else {
            $ticket->setRelation('inventoryMovements', collect());
        }

        return view('tickets.show', [
            'ticket' => $ticket,
            'statusOptions' => Conversation::ticketStatusOptions(),
            'inventoryItems' => $inventoryItems,
            'inventoryModuleReady' => $inventoryModuleReady,
        ]);
    }

    public function updateStatus(Request $request, Conversation $ticket): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);
        abort_unless($this->canAccessTicket($request, $ticket, $organization), 403);
        $ticket->loadMissing(['contact', 'whatsappInstance']);

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(Conversation::ticketStatusOptions()))],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldStatus = $ticket->status;
        $newStatus = $validated['status'];

        $ticket->forceFill([
            'status' => $newStatus === 'resolved' ? 'resolved' : $newStatus,
            'closed_at' => in_array($newStatus, ['resolved', 'canceled', 'closed'], true) ? now() : null,
            'closed_by' => in_array($newStatus, ['resolved', 'canceled', 'closed'], true) ? $request->user()?->id : null,
        ])->save();

        $ticket->events()->create([
            'organization_id' => $ticket->organization_id,
            'department_id' => $ticket->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'ticket.status_changed',
            'description' => 'Status do chamado alterado.',
            'metadata' => [
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'note' => $validated['note'] ?? null,
            ],
        ]);

        if (filled($validated['note'] ?? null)) {
            ConversationMessage::query()->create([
                'organization_id' => $ticket->organization_id,
                'conversation_id' => $ticket->id,
                'department_id' => $ticket->current_department_id,
                'whatsapp_instance_id' => null,
                'direction' => 'outbound',
                'sender_type' => 'attendant',
                'sender_user_id' => $request->user()?->id,
                'message_type' => 'text',
                'body' => '[Atualizacao de status] '.trim((string) $validated['note']),
                'status' => 'sent_simulated',
                'payload' => ['source' => 'ticket_module'],
                'sent_at' => now(),
            ]);
        }

        $this->notifyCustomerAboutStatusChange($ticket, $newStatus, $validated['note'] ?? null);

        return redirect()
            ->route('tickets.show', $ticket)
            ->with('success', 'Status do chamado atualizado.');
    }

    public function consumeInventory(Request $request, Conversation $ticket): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);
        abort_unless($this->canAccessTicket($request, $ticket, $organization), 403);

        if (! $this->inventoryTablesExist()) {
            return redirect()
                ->route('tickets.show', $ticket)
                ->with('warning', 'O modulo de inventario ainda nao foi migrado neste ambiente. Rode as migrations pendentes antes de registrar baixas.');
        }

        $validated = $request->validate([
            'inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('organization_id', $organization->id)],
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($validated, $organization, $request, $ticket) {
            $item = InventoryItem::query()
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->findOrFail($validated['inventory_item_id']);

            abort_if($item->current_stock < $validated['quantity'], 422, 'Estoque insuficiente para essa baixa.');

            $before = $item->current_stock;
            $after = $before - (int) $validated['quantity'];

            $item->forceFill([
                'current_stock' => $after,
            ])->save();

            InventoryMovement::query()->create([
                'organization_id' => $organization->id,
                'inventory_item_id' => $item->id,
                'conversation_id' => $ticket->id,
                'user_id' => $request->user()?->id,
                'type' => InventoryMovement::TYPE_OUT,
                'quantity' => (int) $validated['quantity'],
                'stock_before' => $before,
                'stock_after' => $after,
                'notes' => $validated['notes'] ?? 'Baixa vinculada ao chamado.',
                'metadata' => [
                    'ticket_reference' => $ticket->internalReferenceCode(),
                ],
            ]);

            $ticket->events()->create([
                'organization_id' => $ticket->organization_id,
                'department_id' => $ticket->current_department_id,
                'user_id' => $request->user()?->id,
                'event_type' => 'ticket.inventory_consumed',
                'description' => 'Item baixado do estoque para atendimento do chamado.',
                'metadata' => [
                    'inventory_item_id' => $item->id,
                    'inventory_item_name' => $item->name,
                    'quantity' => (int) $validated['quantity'],
                    'stock_after' => $after,
                ],
            ]);
        });

        return redirect()
            ->route('tickets.show', $ticket)
            ->with('success', 'Baixa de estoque registrada no chamado.');
    }

    public function inventory(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);

        $inventoryModuleReady = $this->inventoryTablesExist();
        $items = collect();
        $recentMovements = collect();

        if ($inventoryModuleReady) {
            $items = InventoryItem::query()
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->get();

            $recentMovements = InventoryMovement::query()
                ->with(['item', 'conversation', 'user'])
                ->where('organization_id', $organization->id)
                ->latest('id')
                ->limit(20)
                ->get();
        }

        return view('tickets.inventory', compact('items', 'recentMovements', 'inventoryModuleReady'));
    }

    public function storeInventory(Request $request): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);

        if (! $this->inventoryTablesExist()) {
            return redirect()
                ->route('inventory.index')
                ->with('warning', 'O modulo de inventario ainda nao foi migrado neste ambiente. Rode as migrations pendentes antes de cadastrar itens.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
            'current_stock' => ['required', 'integer', 'min:0'],
            'min_stock' => ['required', 'integer', 'min:0'],
        ]);

        InventoryItem::query()->create([
            'organization_id' => $organization->id,
            'name' => $validated['name'],
            'sku' => $validated['sku'] ?? null,
            'unit' => $validated['unit'],
            'description' => $validated['description'] ?? null,
            'current_stock' => (int) $validated['current_stock'],
            'min_stock' => (int) $validated['min_stock'],
            'is_active' => true,
        ]);

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Item de estoque cadastrado.');
    }

    public function updateInventory(Request $request, InventoryItem $item): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);
        abort_unless($item->organization_id === $organization->id, 404);

        if (! $this->inventoryTablesExist()) {
            return redirect()
                ->route('inventory.index')
                ->with('warning', 'O modulo de inventario ainda nao foi migrado neste ambiente. Rode as migrations pendentes antes de atualizar itens.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
            'current_stock' => ['required', 'integer', 'min:0'],
            'min_stock' => ['required', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $item->update([
            'name' => $validated['name'],
            'sku' => $validated['sku'] ?? null,
            'unit' => $validated['unit'],
            'description' => $validated['description'] ?? null,
            'current_stock' => (int) $validated['current_stock'],
            'min_stock' => (int) $validated['min_stock'],
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Item de estoque atualizado.');
    }

    private function canAccessTicket(Request $request, Conversation $ticket, Organization $organization): bool
    {
        if (! $ticket->isTicket() || $ticket->organization_id !== $organization->id) {
            return false;
        }

        if ($request->user()?->hasGlobalManagementAccess()) {
            return true;
        }

        $ticketDepartmentIds = $request->user()?->departments()
            ->wherePivot('is_active', true)
            ->where('departments.is_ticket_department', true)
            ->pluck('departments.id')
            ->all() ?? [];

        return in_array($ticket->current_department_id, $ticketDepartmentIds, true);
    }

    private function inventoryTablesExist(): bool
    {
        return Schema::hasTable('inventory_items') && Schema::hasTable('inventory_movements');
    }

    private function ticketQuery(Request $request, Organization $organization)
    {
        $query = Conversation::query()
            ->with(['currentDepartment', 'assignedUser', 'requesterUser', 'contact'])
            ->where('organization_id', $organization->id)
            ->where('metadata->internal_request_type', 'ticket')
            ->orderByRaw("case when status in ('waiting','analysis','open','paused') then 0 else 1 end")
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (! $request->user()?->hasGlobalManagementAccess()) {
            $ticketDepartmentIds = $request->user()->departments()
                ->wherePivot('is_active', true)
                ->where('departments.is_ticket_department', true)
                ->pluck('departments.id')
                ->all();

            $query->whereIn('current_department_id', $ticketDepartmentIds);
        }

        return $query;
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return Organization::query()->orderBy('id')->first();
    }

    private function notifyCustomerAboutStatusChange(Conversation $ticket, string $newStatus, ?string $note): void
    {
        $body = $this->buildStatusNotificationBody($ticket, $newStatus, $note);
        $message = $this->messageService->createSystemOutboundMessage($ticket, $body, [
            'source' => 'ticket_status_update',
        ]);

        if ($this->shouldSendRealMessage($ticket)) {
            try {
                $response = $ticket->whatsappInstance?->isCloudApiProvider()
                    ? $this->whatsAppCloudApiService->sendText(
                        $ticket->whatsappInstance,
                        (string) $ticket->contact?->phone,
                        $body
                    )
                    : $this->evolutionGoService->sendText(
                        $ticket->whatsappInstance,
                        (string) $ticket->contact?->phone,
                        $body
                    );

                if (! $response['ok']) {
                    $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                        'A Evolution Go retornou erro ao enviar a atualizacao de status do chamado.',
                        $response['status'] ?? null,
                        $response['body'] ?? null
                    );
                    $this->messageService->markAsFailed($message, $errorPayload);
                    $this->registerTicketNotificationEvent($ticket, 'ticket.status_customer_notification_failed', 'Falha ao enviar atualizacao de status para o cliente.', $message->id);

                    return;
                }

                $this->messageService->markAsSent($message, $response);
                $this->updateConversationAfterOutboundMessage($ticket, $message);
                $this->registerTicketNotificationEvent($ticket, 'ticket.status_customer_notified', 'Atualizacao de status enviada ao cliente.', $message->id);

                return;
            } catch (Throwable $exception) {
                Log::warning('Ticket status notification failed.', [
                    'conversation_id' => $ticket->id,
                    'message_id' => $message->id,
                    'whatsapp_instance_id' => $ticket->whatsapp_instance_id,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    'Falha inesperada ao enviar a atualizacao de status do chamado.',
                    null,
                    [
                        'exception' => $exception::class,
                        'error' => $exception->getMessage(),
                    ]
                );
                $this->messageService->markAsFailed($message, $errorPayload);
                $this->registerTicketNotificationEvent($ticket, 'ticket.status_customer_notification_failed', 'Falha inesperada ao enviar atualizacao de status para o cliente.', $message->id);

                return;
            }
        }

        $this->messageService->markAsSentSimulated($message);
        $this->updateConversationAfterOutboundMessage($ticket, $message);
        $this->registerTicketNotificationEvent($ticket, 'ticket.status_customer_notified', 'Atualizacao de status registrada em modo simulado para o cliente.', $message->id);
    }

    private function buildStatusNotificationBody(Conversation $ticket, string $newStatus, ?string $note): string
    {
        $lines = [
            'Atualizacao do chamado '.$ticket->internalReferenceCode().':',
            'Novo status: '.Conversation::ticketStatusLabel($newStatus).'.',
        ];

        if (filled($note)) {
            $lines[] = 'Observacao: '.trim((string) $note);
        }

        return implode("\n", $lines);
    }

    private function shouldSendRealMessage(Conversation $ticket): bool
    {
        $instance = $ticket->whatsappInstance;

        if (! $instance || blank($ticket->contact?->phone)) {
            return false;
        }

        return $instance->canSendOutboundMessages();
    }

    private function updateConversationAfterOutboundMessage(Conversation $ticket, ConversationMessage $message): void
    {
        $ticket->forceFill([
            'last_message' => $message->body,
            'last_message_at' => now(),
            'first_response_at' => $ticket->first_response_at ?: now(),
        ])->save();
    }

    private function registerTicketNotificationEvent(Conversation $ticket, string $eventType, string $description, int $messageId): void
    {
        $ticket->events()->create([
            'organization_id' => $ticket->organization_id,
            'department_id' => $ticket->current_department_id,
            'event_type' => $eventType,
            'description' => $description,
            'metadata' => [
                'message_id' => $messageId,
            ],
        ]);
    }
}
