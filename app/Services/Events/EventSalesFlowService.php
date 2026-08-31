<?php

namespace App\Services\Events;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\EventSector;
use App\Models\User;
use App\Services\Payments\PaymentFlowService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Support\BrazilianMoney;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class EventSalesFlowService
{
    private const FLOW_FLAG = 'event_sales_flow_active';

    public function __construct(
        private readonly EventAuthorizationService $authorization,
        private readonly EventCartService $carts,
        private readonly EventTableAllocator $allocator,
        private readonly PaymentFlowService $payments,
        private readonly MessageService $messages,
        private readonly EvolutionGoService $evolution,
        private readonly WhatsAppCloudApiService $cloudApi,
    ) {}

    public function start(Conversation $conversation, ?User $actor = null, bool $force = false): string
    {
        $conversation->loadMissing(['currentDepartment', 'contact', 'whatsappInstance']);
        $department = $conversation->currentDepartment;
        if (! $department?->event_table_sales_enabled) {
            throw new RuntimeException('A venda de mesas nao esta habilitada neste departamento.');
        }
        if (! $department->payment_enabled || ! $department->paymentMethodEnabled('pix') || ! $department->paymentProviderIsValidated()) {
            throw new RuntimeException('Configure e valide o pagamento PIX do departamento antes de vender mesas.');
        }
        if ($actor && ! $actor->canSellEventTables($department->id)) {
            throw new RuntimeException('Voce nao possui acesso a este departamento.');
        }
        if ($this->payments->promptExistingOrderIfNeeded($conversation)) {
            return 'Pedido existente identificado e apresentado ao cliente.';
        }
        if (! $force && $this->isActive($conversation)) {
            return 'O fluxo de venda de mesas ja esta ativo.';
        }

        $events = $this->availableEvents($department);
        if ($events->isEmpty()) {
            throw new RuntimeException('Nao ha eventos com vendas abertas para este departamento.');
        }
        $metadata = $this->clearFlow($conversation->metadata ?? []);
        unset($metadata['awaiting_sales_menu_choice'], $metadata['sales_menu_prompted_at']);
        $metadata[self::FLOW_FLAG] = true;
        $metadata['event_sales_flow_step'] = 'event_selection';
        $metadata['event_sales_started_by_user_id'] = $actor?->id;
        $metadata['event_sales_started_at'] = now()->toISOString();
        $metadata['event_sales_flow_data'] = [];
        $conversation->update(['metadata' => $metadata]);
        $this->send($conversation, $this->eventsMessage($events), 'event.flow.started');

        return 'Venda guiada de mesas iniciada.';
    }

    public function promptIfEligible(Conversation $conversation, ?ConversationMessage $trigger = null): bool
    {
        $conversation->loadMissing('currentDepartment');
        $metadata = $conversation->metadata ?? [];
        if ($this->isActive($conversation) || ($metadata['payment_flow_active'] ?? false) || ($metadata['event_sales_handoff_to_human'] ?? false)) {
            return false;
        }
        if (! $conversation->currentDepartment?->event_table_sales_enabled || $this->availableEvents($conversation->currentDepartment)->isEmpty()) {
            return false;
        }
        try {
            $this->start($conversation);

            return true;
        } catch (RuntimeException $exception) {
            Log::warning('Event table sales flow could not be started automatically.', [
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'reason' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return array<string, bool|int|null|string>
     */
    public function eligibilitySnapshot(?Conversation $conversation): array
    {
        $department = $conversation?->currentDepartment;
        $metadata = $conversation?->metadata ?? [];

        return [
            'department_exists' => $department !== null,
            'event_table_sales_enabled' => (bool) ($department?->event_table_sales_enabled ?? false),
            'payment_enabled' => (bool) ($department?->payment_enabled ?? false),
            'pix_enabled' => (bool) ($department?->paymentMethodEnabled('pix') ?? false),
            'payment_provider' => $department?->payment_provider,
            'provider_validated' => (bool) ($department?->paymentProviderIsValidated() ?? false),
            'open_event_count' => $department ? $this->availableEvents($department)->count() : 0,
            'flow_active' => (bool) ($metadata[self::FLOW_FLAG] ?? false),
            'payment_flow_active' => (bool) ($metadata['payment_flow_active'] ?? false),
            'handoff_to_human' => (bool) ($metadata['event_sales_handoff_to_human'] ?? false),
        ];
    }

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $message): bool
    {
        if (! $this->isActive($conversation)) {
            return false;
        }
        $body = trim((string) $message->body);
        $step = (string) (($conversation->metadata ?? [])['event_sales_flow_step'] ?? '');
        if ($body === '') {
            $this->send($conversation, 'Responda com a opcao solicitada para continuar.', 'event.flow.empty');

            return true;
        }

        try {
            return match ($step) {
                'event_selection' => $this->selectEvent($conversation, $body),
                'sector_selection' => $this->selectSector($conversation, $body),
                'quantity' => $this->selectQuantity($conversation, $body),
                'cart_action' => $this->cartAction($conversation, $body),
                default => false,
            };
        } catch (RuntimeException $exception) {
            $this->send($conversation, $exception->getMessage(), 'event.flow.error');

            return true;
        }
    }

    public function isActive(Conversation $conversation): bool
    {
        return (bool) (($conversation->metadata ?? [])[self::FLOW_FLAG] ?? false);
    }

    private function selectEvent(Conversation $conversation, string $body): bool
    {
        $events = $this->availableEvents($conversation->currentDepartment);
        $event = ctype_digit($body) ? $events->values()->get((int) $body - 1) : $events->first(fn (Event $event) => Str::lower(Str::ascii($event->name)) === Str::lower(Str::ascii($body)));
        if (! $event) {
            $this->send($conversation, "Evento invalido.\n\n".$this->eventsMessage($events), 'event.flow.invalid_event');

            return true;
        }
        $cart = $this->carts->findOrCreate($conversation, $event, User::query()->find(($conversation->metadata ?? [])['event_sales_started_by_user_id'] ?? null));
        $this->updateFlow($conversation, ['event_id' => $event->id, 'event_cart_id' => $cart->id], 'sector_selection');
        $this->send($conversation, "🎟 Evento: {$event->name}\n\n".$this->sectorsMessage($event), 'event.flow.sectors');

        return true;
    }

    private function selectSector(Conversation $conversation, string $body): bool
    {
        $data = $this->data($conversation);
        $event = Event::query()->with(['sectors' => fn ($query) => $query->where('is_active', true)])->findOrFail((int) ($data['event_id'] ?? 0));
        $sectors = $event->sectors->values();
        $sector = ctype_digit($body) ? $sectors->get((int) $body - 1) : $sectors->first(fn (EventSector $sector) => in_array(Str::lower(Str::ascii($body)), [Str::lower(Str::ascii($sector->name)), Str::lower($sector->code)], true));
        if (! $sector) {
            $this->send($conversation, "Setor invalido.\n\n".$this->sectorsMessage($event), 'event.flow.invalid_sector');

            return true;
        }
        $this->updateFlow($conversation, ['sector_id' => $sector->id], 'quantity');
        $this->send($conversation, "Quantas mesas do {$sector->name} voce deseja?", 'event.flow.quantity');

        return true;
    }

    private function selectQuantity(Conversation $conversation, string $body): bool
    {
        if (! ctype_digit($body)) {
            throw new RuntimeException('Informe apenas a quantidade numerica de mesas.');
        }
        $data = $this->data($conversation);
        $cart = EventCart::query()->findOrFail((int) ($data['event_cart_id'] ?? 0));
        $sector = EventSector::query()->findOrFail((int) ($data['sector_id'] ?? 0));
        $item = $this->allocator->allocate($cart, $sector, (int) $body);
        $cart = $cart->fresh(['event', 'items' => fn ($query) => $query->where('status', 'active'), 'items.sector', 'items.tables']);
        $this->updateFlow($conversation, ['sector_id' => null], 'cart_action');
        $this->send($conversation, "Adicionamos ao seu carrinho:\n\n{$sector->name}\nMesas ".$item->tables->pluck('number')->implode(', ')."\nQuantidade: {$item->quantity}\nSubtotal: ".BrazilianMoney::format($item->subtotal)."\n\n".$this->cartActions(), 'event.flow.cart_updated');

        return true;
    }

    private function cartAction(Conversation $conversation, string $body): bool
    {
        $normalized = Str::lower(Str::ascii($body));
        $data = $this->data($conversation);
        $cart = EventCart::query()->with(['event', 'items' => fn ($query) => $query->where('status', 'active'), 'items.sector', 'items.tables'])->findOrFail((int) ($data['event_cart_id'] ?? 0));
        if (preg_match('/^(?:remover|remove)\s+(\d+)$/', $normalized, $matches)) {
            $item = $cart->items->values()->get((int) $matches[1] - 1);
            if (! $item) {
                throw new RuntimeException('Item invalido para remocao.');
            }
            $cart = $this->carts->removeItem($item);
            $this->send($conversation, $this->cartMessage($cart)."\n\n".$this->cartActions(), 'event.flow.item_removed');

            return true;
        }
        if (in_array($normalized, ['1', 'outro setor', 'mais'], true)) {
            $this->updateFlow($conversation, [], 'sector_selection');
            $this->send($conversation, $this->sectorsMessage($cart->event), 'event.flow.sectors_repeat');

            return true;
        }
        if (in_array($normalized, ['2', 'ver carrinho', 'carrinho'], true)) {
            $this->send($conversation, $this->cartMessage($cart)."\n\nPara remover, responda REMOVER seguido do numero do item.\n\n".$this->cartActions(), 'event.flow.cart');

            return true;
        }
        if (in_array($normalized, ['3', 'finalizar', 'checkout'], true)) {
            $actor = User::query()->find(($conversation->metadata ?? [])['event_sales_started_by_user_id'] ?? null);
            $this->clearConversationFlow($conversation, true);
            $this->payments->startForEventCart($cart, $actor);

            return true;
        }
        if (in_array($normalized, ['4', 'cancelar', 'cancela'], true)) {
            $this->carts->cancel($cart, 'customer_canceled');
            $this->clearConversationFlow($conversation, true);
            $this->payments->promptAfterPurchaseCancellation($conversation);

            return true;
        }
        $this->send($conversation, $this->cartActions(), 'event.flow.invalid_action');

        return true;
    }

    private function availableEvents(Department $department): Collection
    {
        return Event::query()->where('organization_id', $department->organization_id)->where('status', Event::STATUS_ACTIVE)->where('sales_start_at', '<=', now())->where('sales_end_at', '>=', now())->where(function ($query) use ($department) {
            $query->where('available_to_all_enabled_departments', true)->orWhereHas('departments', fn ($q) => $q->where('departments.id', $department->id));
        })->orderBy('starts_at')->get();
    }

    private function eventsMessage(Collection $events): string
    {
        return "Eventos disponiveis:\n\n".$events->values()->map(fn (Event $event, int $i) => ($i + 1).". {$event->name} — ".$event->starts_at->format('d/m/Y H:i').($event->location ? " — {$event->location}" : ''))->implode("\n")."\n\nResponda com o numero do evento.";
    }

    private function sectorsMessage(Event $event): string
    {
        $event->loadMissing(['sectors' => fn ($query) => $query->where('is_active', true)]);

        return "Escolha o setor:\n\n".$event->sectors->values()->map(fn (EventSector $sector, int $i) => ($i + 1).". {$sector->name} — {$sector->formattedPrice()} por mesa")->implode("\n")."\n\nResponda com o numero do setor.";
    }

    private function cartActions(): string
    {
        return "Deseja:\n1. Escolher outro setor\n2. Ver carrinho\n3. Finalizar compra\n4. Cancelar";
    }

    private function cartMessage(EventCart $cart): string
    {
        $lines = ["Carrinho — {$cart->event->name}", ''];
        foreach ($cart->items->where('status', 'active')->values() as $i => $item) {
            $lines[] = ($i + 1).". {$item->sector->name}";
            $lines[] = 'Mesas '.$item->tables->pluck('number')->implode(', ');
            $lines[] = "{$item->quantity} x ".BrazilianMoney::format($item->unit_amount);
            $lines[] = 'Subtotal: '.BrazilianMoney::format($item->subtotal);
            $lines[] = '';
        } $lines[] = 'TOTAL: '.BrazilianMoney::format($cart->total_amount);
        $lines[] = 'Reserva ate: '.$cart->expires_at->format('d/m/Y H:i');

        return implode("\n", $lines);
    }

    private function data(Conversation $conversation): array
    {
        return ($conversation->metadata ?? [])['event_sales_flow_data'] ?? [];
    }

    private function updateFlow(Conversation $conversation, array $data, string $step): void
    {
        $metadata = $conversation->metadata ?? [];
        $metadata['event_sales_flow_data'] = array_merge($metadata['event_sales_flow_data'] ?? [], $data);
        $metadata['event_sales_flow_step'] = $step;
        $conversation->update(['metadata' => $metadata]);
    }

    private function clearFlow(array $metadata): array
    {
        unset($metadata[self::FLOW_FLAG], $metadata['event_sales_flow_step'], $metadata['event_sales_flow_data'], $metadata['event_sales_started_by_user_id'], $metadata['event_sales_started_at']);

        return $metadata;
    }

    private function clearConversationFlow(Conversation $conversation, bool $handoffToPayment = false): void
    {
        $metadata = $this->clearFlow($conversation->metadata ?? []);
        if (! $handoffToPayment) {
            $metadata['event_sales_handoff_to_human'] = true;
        } $conversation->update(['metadata' => $metadata]);
    }

    private function send(Conversation $conversation, string $body, string $eventType): void
    {
        $message = $this->messages->createSystemOutboundMessage($conversation, $body, ['source' => 'event_sales_flow', 'event_type' => $eventType]);
        try {
            $response = $conversation->whatsappInstance?->isCloudApiProvider() ? $this->cloudApi->sendText($conversation->whatsappInstance, (string) $conversation->contact?->phone, $body) : $this->evolution->sendText($conversation->whatsappInstance, (string) $conversation->contact?->phone, $body);
            ($response['ok'] ?? false) ? $this->messages->markAsSent($message, $response) : $this->messages->markAsFailed($message, $response);
        } catch (Throwable $e) {
            $this->messages->markAsFailed($message, ['message' => $e->getMessage()]);
        }
    }
}
