<?php

namespace App\Services\Events;

use App\Models\EventCart;
use App\Models\EventCartItem;
use App\Models\EventSector;
use App\Models\EventTable;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EventTableAllocator
{
    public function __construct(private readonly EventCartService $carts, private readonly EventAuditService $audit) {}

    public function allocate(EventCart $cart, EventSector $sector, int $quantity): EventCartItem
    {
        if ($quantity < 1 || $quantity > 100) {
            throw new RuntimeException('Informe uma quantidade entre 1 e 100 mesas.');
        }

        return DB::transaction(function () use ($cart, $sector, $quantity) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $cart->loadMissing(['event', 'department']);
            if ($cart->status !== EventCart::STATUS_OPEN || $cart->isExpired()) {
                throw new RuntimeException('O carrinho expirou ou nao esta mais aberto.');
            }
            if (! $cart->event->salesAreOpen() || ! $cart->event->authorizesDepartment($cart->department)) {
                throw new RuntimeException('O evento nao esta disponivel para este departamento.');
            }
            if ($sector->event_id !== $cart->event_id || ! $sector->is_active) {
                throw new RuntimeException('Setor invalido ou inativo.');
            }

            $tables = EventTable::query()->where('sector_id', $sector->id)->where('is_active', true)->where('is_blocked', false)->whereNull('sold_payment_id')->whereNull('manual_sale_id')->orderBy('sequence')->lockForUpdate()->get();
            EventTableLock::query()->whereIn('event_table_id', $tables->pluck('id'))->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->where('expires_at', '<=', now())->update(['status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(), 'release_reason' => 'expired_lazy']);
            $lockedIds = EventTableLock::query()->whereIn('event_table_id', $tables->pluck('id'))->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->where('expires_at', '>', now())->pluck('event_table_id')->all();
            $available = $tables->reject(fn (EventTable $table) => in_array($table->id, $lockedIds, true))->values();
            $selected = $this->selectTables($available, $quantity, (string) $cart->event->allocation_strategy, (bool) $cart->event->allow_split_tables);
            if ($selected->count() !== $quantity) {
                throw new RuntimeException($cart->event->allow_split_tables ? 'Nao ha mesas suficientes neste setor.' : "Nao existem {$quantity} mesas consecutivas disponiveis neste setor.");
            }

            $unitAmounts = $selected->map(fn (EventTable $table) => $table->price())->unique();
            if ($unitAmounts->count() !== 1) {
                throw new RuntimeException('As mesas selecionadas possuem valores diferentes e devem ser adicionadas separadamente.');
            }
            $unitAmount = (int) $unitAmounts->first();
            $item = EventCartItem::query()->create(['event_cart_id' => $cart->id, 'sector_id' => $sector->id, 'unit_amount' => $unitAmount, 'quantity' => $quantity, 'subtotal' => $unitAmount * $quantity, 'status' => 'active']);
            $item->tables()->attach($selected->pluck('id')->all());
            foreach ($selected as $table) {
                EventTableLock::query()->create(['organization_id' => $cart->organization_id, 'event_id' => $cart->event_id, 'event_table_id' => $table->id, 'event_cart_id' => $cart->id, 'event_cart_item_id' => $item->id, 'contact_id' => $cart->contact_id, 'conversation_id' => $cart->conversation_id, 'department_id' => $cart->department_id, 'status' => EventTableLock::STATUS_ACTIVE, 'locked_at' => now(), 'expires_at' => $cart->expires_at]);
                EventTableActivity::query()->create([
                    'organization_id' => $cart->organization_id, 'event_id' => $cart->event_id,
                    'event_table_id' => $table->id, 'user_id' => $cart->user_id,
                    'action' => 'table_reserved', 'before_state' => ['status' => 'available'],
                    'after_state' => ['status' => 'reserved', 'event_cart_id' => $cart->id],
                    'created_at' => now(),
                ]);
            }
            $this->carts->recalculate($cart);
            $this->audit->record($cart, 'event.tables.locked', 'Mesas adicionadas ao carrinho e bloqueadas.', ['sector_id' => $sector->id, 'table_ids' => $selected->pluck('id')->all(), 'numbers' => $selected->pluck('number')->all()]);

            return $item->fresh(['sector', 'tables']);
        }, 3);
    }

    public function selectTables(Collection $available, int $quantity, string $strategy = 'contiguous_preferred', bool $allowSplit = true): Collection
    {
        $available = $available->sortBy('sequence')->values();
        if ($strategy !== 'any_available') {
            $block = collect();
            $previous = null;
            foreach ($available as $table) {
                if ($previous === null || $table->sequence === $previous + 1) {
                    $block->push($table);
                } else {
                    $block = collect([$table]);
                }
                if ($block->count() >= $quantity) {
                    return $block->take($quantity)->values();
                }
                $previous = $table->sequence;
            }
        }
        if ($strategy === 'contiguous_required' || ! $allowSplit) {
            return collect();
        }

        return $available->take($quantity)->values();
    }
}
