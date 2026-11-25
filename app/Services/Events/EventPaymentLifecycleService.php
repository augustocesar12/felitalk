<?php

namespace App\Services\Events;

use App\Models\ConversationPayment;
use App\Models\EventCart;
use App\Models\EventTable;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EventPaymentLifecycleService
{
    public function __construct(private readonly EventAuditService $audit) {}

    public function beginCheckout(EventCart $cart): EventCart
    {
        return DB::transaction(function () use ($cart) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if ($cart->status !== EventCart::STATUS_OPEN || $cart->isExpired()) {
                throw new RuntimeException('O carrinho expirou ou nao esta mais disponivel para checkout.');
            }
            if (! $cart->items()->where('status', 'active')->exists()) {
                throw new RuntimeException('O carrinho esta vazio.');
            }
            $validLocks = $cart->locks()->where('status', EventTableLock::STATUS_ACTIVE)->where('expires_at', '>', now())->count();
            $tableCount = $cart->items()->where('status', 'active')->withCount('tables')->get()->sum('tables_count');
            if ($validLocks !== $tableCount) {
                throw new RuntimeException('Uma ou mais reservas expiraram. Monte o carrinho novamente.');
            }
            $cart->update(['status' => EventCart::STATUS_CHECKOUT, 'checkout_at' => now()]);
            $this->audit->record($cart, 'event.checkout.started', 'Checkout do evento iniciado.');

            return $cart->fresh(['event', 'items.sector', 'items.tables']);
        });
    }

    public function validateForCharge(int $cartId): EventCart
    {
        $cart = EventCart::query()->with(['event', 'department', 'items' => fn ($query) => $query->where('status', 'active'), 'items.sector', 'items.tables'])->findOrFail($cartId);
        if ($cart->status !== EventCart::STATUS_CHECKOUT || $cart->isExpired()) {
            throw new RuntimeException('O checkout de mesas expirou. Inicie uma nova compra.');
        }
        if (! $cart->event->salesAreOpen() || ! $cart->event->authorizesDepartment($cart->department)) {
            throw new RuntimeException('As vendas deste evento nao estao mais abertas.');
        }
        if ($cart->locks()->where('status', EventTableLock::STATUS_ACTIVE)->where('expires_at', '>', now())->count() !== $cart->items->sum(fn ($item) => $item->tables->count())) {
            throw new RuntimeException('Uma ou mais mesas nao estao mais reservadas para este carrinho.');
        }

        return $cart;
    }

    public function markAwaitingPayment(EventCart $cart, ConversationPayment $payment): void
    {
        $expiresAt = $payment->expires_at ?: $cart->expires_at;
        $cart->update(['status' => EventCart::STATUS_AWAITING_PAYMENT, 'expires_at' => $expiresAt]);
        $cart->locks()->where('status', EventTableLock::STATUS_ACTIVE)->update(['status' => EventTableLock::STATUS_AWAITING_PAYMENT, 'expires_at' => $expiresAt]);
        $this->audit->record($cart, 'event.payment.created', 'Cobranca PIX criada usando o provider do departamento.', ['payment_id' => $payment->id, 'provider' => $payment->provider]);
    }

    public function markPaid(ConversationPayment $payment, array $payload): bool
    {
        return DB::transaction(function () use ($payment, $payload) {
            $payment = ConversationPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'paid') {
                return false;
            }
            if ($payment->event_cart_id) {
                $cartState = EventCart::query()->whereKey($payment->event_cart_id)->lockForUpdate()->firstOrFail();
                $validLockCount = $cartState->locks()->where('status', EventTableLock::STATUS_AWAITING_PAYMENT)->where('expires_at', '>', now())->count();
                $expectedTableCount = $cartState->items()->where('status', 'active')->withCount('tables')->get()->sum('tables_count');
                if ($cartState->status !== EventCart::STATUS_AWAITING_PAYMENT || $payment->status !== 'pending' || $validLockCount !== $expectedTableCount) {
                    $payment->update(['provider_payload' => array_merge($payment->provider_payload ?? [], ['late_or_invalid_paid_webhook' => $payload])]);
                    $this->audit->record($cartState, 'event.payment.late_approval_ignored', 'Aprovacao recebida apos expiracao/cancelamento; venda automatica ignorada.', ['payment_id' => $payment->id]);

                    return false;
                }
            }
            $payment->update(['status' => 'paid', 'paid_at' => now(), 'provider_payload' => array_merge($payment->provider_payload ?? [], ['last_webhook' => $payload])]);
            if (! $payment->event_cart_id) {
                return true;
            }

            $cart = $cartState;
            $tableIds = $cart->items()->where('status', 'active')->with('tables:id')->get()->flatMap->tables->pluck('id')->unique()->values();
            $tables = EventTable::query()->whereIn('id', $tableIds)->lockForUpdate()->get();
            if ($tables->contains(fn (EventTable $table) => $table->manual_sale_id !== null
                || ($table->sold_payment_id !== null && $table->sold_payment_id !== $payment->id))) {
                throw new RuntimeException('Conflito ao confirmar mesas ja vendidas.');
            }
            EventTable::query()->whereIn('id', $tableIds)->update(['sold_payment_id' => $payment->id, 'sold_at' => now()]);
            foreach ($tableIds as $tableId) {
                EventTableActivity::query()->create([
                    'organization_id' => $cart->organization_id, 'event_id' => $cart->event_id,
                    'event_table_id' => $tableId, 'user_id' => $cart->user_id,
                    'action' => 'gateway_sale_confirmed',
                    'before_state' => ['status' => 'awaiting_payment', 'event_cart_id' => $cart->id],
                    'after_state' => ['status' => 'sold', 'payment_id' => $payment->id],
                    'created_at' => now(),
                ]);
            }
            $cart->update(['status' => EventCart::STATUS_COMPLETED, 'completed_at' => now()]);
            $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->update(['status' => EventTableLock::STATUS_CONVERTED]);
            $this->audit->record($cart, 'event.sale.confirmed', 'Pagamento aprovado e mesas vendidas.', ['payment_id' => $payment->id, 'table_ids' => $tableIds->all()]);

            return true;
        }, 3);
    }

    public function markInactive(ConversationPayment $payment, string $status, array $payload = []): bool
    {
        return DB::transaction(function () use ($payment, $status, $payload) {
            $payment = ConversationPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $isPaidRefund = $payment->status === 'paid' && $status === 'refunded';

            if (! $isPaidRefund && in_array($payment->status, ['paid', 'failed', 'expired', 'canceled', 'refunded'], true)) {
                return false;
            }
            $payment->update(['status' => $status, 'provider_payload' => array_merge($payment->provider_payload ?? [], ['last_webhook' => $payload])]);
            if (! $payment->event_cart_id) {
                return true;
            }
            $cart = EventCart::query()->whereKey($payment->event_cart_id)->lockForUpdate()->firstOrFail();

            if ($isPaidRefund) {
                EventTable::query()
                    ->where('sold_payment_id', $payment->id)
                    ->lockForUpdate()
                    ->update(['sold_payment_id' => null, 'sold_at' => null]);
                $cart->update([
                    'status' => EventCart::STATUS_CANCELED,
                    'completed_at' => null,
                    'canceled_at' => now(),
                ]);
                $cart->locks()
                    ->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT, EventTableLock::STATUS_CONVERTED])
                    ->update([
                        'status' => EventTableLock::STATUS_RELEASED,
                        'released_at' => now(),
                        'release_reason' => 'payment_refunded_by_provider',
                    ]);
                $this->audit->record($cart, 'event.payment.refunded', 'Pagamento cancelado no provider; venda desfeita e mesas liberadas.', ['payment_id' => $payment->id]);

                return true;
            }

            if ($status === 'failed' && $cart->expires_at->isFuture()) {
                $cart->update([
                    'status' => EventCart::STATUS_OPEN,
                    'checkout_at' => null,
                ]);
                $cart->locks()
                    ->where('status', EventTableLock::STATUS_AWAITING_PAYMENT)
                    ->where('expires_at', '>', now())
                    ->update(['status' => EventTableLock::STATUS_ACTIVE]);
                $this->audit->record($cart, 'event.payment.failed', 'Pagamento recusado; carrinho preservado para nova tentativa.', ['payment_id' => $payment->id]);

                return true;
            }

            $cart->update(['status' => $status === 'expired' ? EventCart::STATUS_EXPIRED : EventCart::STATUS_CANCELED, 'canceled_at' => $status === 'expired' ? null : now()]);
            $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->update(['status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(), 'release_reason' => 'payment_'.$status]);
            $this->audit->record($cart, 'event.payment.'.$status, 'Cobranca encerrada e mesas liberadas.', ['payment_id' => $payment->id]);

            return true;
        });
    }

    public function reopenCheckoutAfterImmediateDecline(EventCart $cart): bool
    {
        return DB::transaction(function () use ($cart) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

            if ($cart->expires_at->isPast()) {
                $cart->update(['status' => EventCart::STATUS_EXPIRED]);
                $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->update([
                    'status' => EventTableLock::STATUS_RELEASED,
                    'released_at' => now(),
                    'release_reason' => 'payment_declined_after_expiration',
                ]);

                return false;
            }

            if (! in_array($cart->status, [EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT], true)) {
                return $cart->status === EventCart::STATUS_OPEN;
            }

            $cart->update([
                'status' => EventCart::STATUS_OPEN,
                'checkout_at' => null,
            ]);
            $cart->locks()->where('status', EventTableLock::STATUS_AWAITING_PAYMENT)->update([
                'status' => EventTableLock::STATUS_ACTIVE,
            ]);
            $this->audit->record($cart, 'event.payment.immediate_decline', 'Pagamento recusado antes da criacao local da cobranca; carrinho preservado.');

            return true;
        });
    }
}
