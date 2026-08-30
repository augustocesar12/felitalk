<?php

namespace App\Services\Events;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\EventCartItem;
use App\Models\EventTableLock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EventCartService
{
    public function __construct(private readonly EventAuditService $audit) {}

    public function findOrCreate(Conversation $conversation, Event $event, ?User $actor = null): EventCart
    {
        return DB::transaction(function () use ($conversation, $event, $actor) {
            Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $this->expireDueForConversation($conversation->id);

            $cart = EventCart::query()
                ->where('conversation_id', $conversation->id)
                ->where('event_id', $event->id)
                ->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT])
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($cart) {
                return $cart;
            }

            $cart = EventCart::query()->create([
                'organization_id' => $conversation->organization_id,
                'event_id' => $event->id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'contact_id' => $conversation->contact_id,
                'user_id' => $actor?->id,
                'status' => EventCart::STATUS_OPEN,
                'expires_at' => now()->addMinutes(max(5, (int) $event->lock_minutes)),
            ]);
            $this->audit->record($cart, 'event.cart.created', 'Carrinho de evento criado.');

            return $cart;
        });
    }

    public function removeItem(EventCartItem $item, string $reason = 'item_removed'): EventCart
    {
        return DB::transaction(function () use ($item, $reason) {
            $item = EventCartItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $cart = EventCart::query()->whereKey($item->event_cart_id)->lockForUpdate()->firstOrFail();
            if ($cart->status !== EventCart::STATUS_OPEN || $item->status !== 'active') {
                throw new RuntimeException('Este item nao pode mais ser removido.');
            }

            EventTableLock::query()->where('event_cart_item_id', $item->id)->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->update([
                'status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(), 'release_reason' => $reason,
            ]);
            $item->update(['status' => 'removed']);
            $this->recalculate($cart);
            $this->audit->record($cart, 'event.cart.item_removed', 'Item removido e mesas liberadas.', ['event_cart_item_id' => $item->id]);

            return $cart->fresh(['items.sector', 'items.tables']);
        });
    }

    public function cancel(EventCart $cart, string $reason = 'canceled'): void
    {
        DB::transaction(function () use ($cart, $reason) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if (in_array($cart->status, [EventCart::STATUS_COMPLETED, EventCart::STATUS_CANCELED, EventCart::STATUS_EXPIRED], true)) {
                return;
            }
            $cart->update(['status' => EventCart::STATUS_CANCELED, 'canceled_at' => now()]);
            if ($cart->payment && $cart->payment->status === 'pending') {
                $cart->payment->update(['status' => 'canceled']);
            }
            $this->releaseLocks($cart, $reason);
            $this->audit->record($cart, 'event.cart.canceled', 'Carrinho cancelado e locks liberados.', ['reason' => $reason]);
        });
    }

    public function expireDue(): int
    {
        $count = 0;
        EventCart::query()->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT])->where('expires_at', '<=', now())->orderBy('id')->chunkById(100, function ($carts) use (&$count) {
            foreach ($carts as $cart) {
                if ($this->expire($cart)) {
                    $count++;
                }
            }
        });

        return $count;
    }

    public function expire(EventCart $cart): bool
    {
        return DB::transaction(function () use ($cart) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if (! in_array($cart->status, [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT], true) || $cart->expires_at->isFuture()) {
                return false;
            }
            $cart->update(['status' => EventCart::STATUS_EXPIRED]);
            $this->releaseLocks($cart, 'expired');
            if ($cart->payment && $cart->payment->status === 'pending') {
                $cart->payment->update(['status' => 'expired']);
            }
            $this->audit->record($cart, 'event.cart.expired', 'Carrinho expirado e locks liberados.');

            return true;
        });
    }

    public function recalculate(EventCart $cart): void
    {
        $cart->update(['total_amount' => (int) $cart->items()->where('status', 'active')->sum('subtotal')]);
    }

    private function expireDueForConversation(int $conversationId): void
    {
        EventCart::query()->where('conversation_id', $conversationId)->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT])->where('expires_at', '<=', now())->get()->each(fn (EventCart $cart) => $this->expire($cart));
    }

    private function releaseLocks(EventCart $cart, string $reason): void
    {
        $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->update(['status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(), 'release_reason' => $reason]);
    }
}
