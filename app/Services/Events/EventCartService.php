<?php

namespace App\Services\Events;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\EventCartItem;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use App\Models\User;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\WhatsApp\MessageService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EventCartService
{
    private const EXPIRATION_MESSAGE = 'Seu carrinho expirou e as mesas reservadas foram liberadas. Este atendimento foi encerrado. Se ainda desejar comprar, envie uma nova mensagem para iniciar novamente.';

    public function __construct(
        private readonly EventAuditService $audit,
        private readonly MessageService $messages,
        private readonly OutboundIntentService $outboundIntents,
    ) {}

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

    public function cancel(EventCart $cart, string $reason = 'canceled', bool $notifyConversation = false, ?User $actor = null): void
    {
        $canceled = DB::transaction(function () use ($cart, $reason, $actor) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if (in_array($cart->status, [EventCart::STATUS_COMPLETED, EventCart::STATUS_CANCELED, EventCart::STATUS_EXPIRED], true)) {
                return false;
            }
            $cart->update(['status' => EventCart::STATUS_CANCELED, 'canceled_at' => now()]);
            $cart->payments()->where('status', 'pending')->update(['status' => 'canceled']);
            $this->releaseLocks($cart, $reason, $actor?->id);
            $this->audit->record($cart, 'event.cart.canceled', 'Carrinho cancelado e locks liberados.', ['reason' => $reason]);

            return true;
        });

        if ($canceled && $notifyConversation) {
            $this->notifyConversationAboutAdministrativeCancellation($cart->fresh());
        }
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
        $tenantContext = app(TenantContext::class);
        if (! $tenantContext->hasTenant()) {
            return $tenantContext->run((int) $cart->organization_id, fn () => $this->expire($cart));
        }
        $tenantContext->assertOrganization((int) $cart->organization_id);
        $expired = DB::transaction(function () use ($cart) {
            $cart = EventCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if (! in_array($cart->status, [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT], true) || $cart->expires_at->isFuture()) {
                return false;
            }
            $cart->update(['status' => EventCart::STATUS_EXPIRED]);
            $this->releaseLocks($cart, 'expired');
            $cart->payments()->where('status', 'pending')->update(['status' => 'expired']);
            $this->audit->record($cart, 'event.cart.expired', 'Carrinho expirado e locks liberados.');

            return true;
        });

        if ($expired) {
            $this->closeConversationAfterExpiration($cart->fresh());
        }

        return $expired;
    }

    public function recalculate(EventCart $cart): void
    {
        $cart->update(['total_amount' => (int) $cart->items()->where('status', 'active')->sum('subtotal')]);
    }

    private function expireDueForConversation(int $conversationId): void
    {
        EventCart::query()->where('conversation_id', $conversationId)->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT])->where('expires_at', '<=', now())->get()->each(fn (EventCart $cart) => $this->expire($cart));
    }

    private function releaseLocks(EventCart $cart, string $reason, ?int $actorId = null): void
    {
        $locks = $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])
            ->lockForUpdate()->get();
        $cart->locks()->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])
            ->update(['status' => EventTableLock::STATUS_RELEASED, 'released_at' => now(), 'release_reason' => $reason]);
        foreach ($locks as $lock) {
            EventTableActivity::query()->create([
                'organization_id' => $cart->organization_id, 'event_id' => $cart->event_id,
                'event_table_id' => $lock->event_table_id, 'user_id' => $actorId,
                'action' => 'table_released',
                'before_state' => ['status' => $lock->status, 'event_cart_id' => $cart->id],
                'after_state' => ['status' => 'available', 'reason' => $reason],
                'created_at' => now(),
            ]);
        }
    }

    private function closeConversationAfterExpiration(EventCart $cart): void
    {
        $conversation = $cart->conversation()->with(['contact', 'whatsappInstance'])->first();

        if (! $conversation || $conversation->status === 'closed') {
            return;
        }

        $hasAnotherActiveCart = EventCart::query()
            ->where('conversation_id', $conversation->id)
            ->whereKeyNot($cart->id)
            ->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT])
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasAnotherActiveCart) {
            return;
        }

        $metadata = $conversation->metadata ?? [];
        unset(
            $metadata['event_sales_flow_active'],
            $metadata['event_sales_flow_step'],
            $metadata['event_sales_flow_data'],
            $metadata['event_sales_started_by_user_id'],
            $metadata['event_sales_started_at'],
            $metadata['payment_flow_active'],
            $metadata['payment_flow_step'],
            $metadata['payment_flow_started_by_user_id'],
            $metadata['payment_flow_started_at'],
            $metadata['payment_flow_department_id'],
            $metadata['payment_flow_data'],
            $metadata['payment_flow_last_error'],
            $metadata['awaiting_sales_menu_choice'],
            $metadata['sales_menu_prompted_at'],
            $metadata['sales_menu_handoff_to_human']
        );
        $metadata['event_cart_expired_at'] = now()->toISOString();
        $metadata['event_cart_expired_id'] = $cart->id;

        $conversation->forceFill([
            'status' => 'closed',
            'closed_by' => null,
            'closed_at' => now(),
            'last_message' => self::EXPIRATION_MESSAGE,
            'last_message_at' => now(),
            'metadata' => $metadata,
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'event_type' => 'conversation.closed',
            'description' => 'Atendimento encerrado automaticamente devido a expiracao do carrinho do evento.',
            'metadata' => [
                'source' => 'event_cart_expiration',
                'event_cart_id' => $cart->id,
            ],
        ]);

        $this->sendExpirationMessage($conversation, $cart);
    }

    private function sendExpirationMessage(Conversation $conversation, EventCart $cart): void
    {
        $body = self::EXPIRATION_MESSAGE;
        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::System,
            OutboundMessagePurpose::Notification,
            [
                'source' => 'event_cart_expiration',
                'event_type' => 'event.cart.expiration_notified',
                'event_cart_id' => $cart->id,
            ],
        );

        try {
            $instance = $conversation->whatsappInstance;

            if (! $instance?->canSendOutboundMessages()) {
                $this->messages->markAsSentSimulated($message);

                return;
            }

            $this->outboundIntents->request($message);
        } catch (Throwable $exception) {
            Log::warning('Event cart expiration notification failed.', [
                'event_cart_id' => $cart->id,
                'conversation_id' => $conversation->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->messages->markAsFailed($message, ['message' => $exception->getMessage()]);
        }
    }

    private function notifyConversationAboutAdministrativeCancellation(EventCart $cart): void
    {
        $conversation = $cart->conversation()->with(['contact', 'whatsappInstance'])->first();

        if (! $conversation) {
            return;
        }

        $metadata = $conversation->metadata ?? [];
        foreach ([
            'event_sales_flow_active',
            'event_sales_flow_step',
            'event_sales_flow_data',
            'event_sales_started_by_user_id',
            'event_sales_started_at',
            'payment_flow_active',
            'payment_flow_step',
            'payment_flow_started_by_user_id',
            'payment_flow_started_at',
            'payment_flow_department_id',
            'payment_flow_data',
            'payment_recovery_active',
            'payment_recovery_step',
            'payment_recovery_payment_id',
            'payment_recovery_event_cart_id',
            'existing_payment_action_active',
            'existing_payment_id',
            'existing_payment_event_cart_id',
            'post_payment_purchase_active',
            'post_payment_payment_id',
            'canceled_purchase_action_active',
        ] as $key) {
            unset($metadata[$key]);
        }
        $metadata['canceled_purchase_action_active'] = true;
        $metadata['administrative_cart_canceled_at'] = now()->toISOString();
        $metadata['administrative_cart_canceled_id'] = $cart->id;
        $body = 'Seu pedido foi cancelado pelo atendimento e as mesas foram liberadas. '
            ."O PIX anterior nao deve mais ser pago.\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento";
        $conversation->forceFill([
            'metadata' => $metadata,
            'last_message' => $body,
            'last_message_at' => now(),
        ])->save();
        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::System,
            OutboundMessagePurpose::Status,
            [
                'source' => 'event_cart_administrative_cancel',
                'event_type' => 'event.cart.administrative_cancel_notified',
                'event_cart_id' => $cart->id,
            ],
        );

        try {
            $instance = $conversation->whatsappInstance;

            if (! $instance?->canSendOutboundMessages()) {
                $this->messages->markAsSentSimulated($message);

                return;
            }

            $this->outboundIntents->request($message);
        } catch (Throwable $exception) {
            Log::warning('Administrative event cart cancellation notification failed.', [
                'event_cart_id' => $cart->id,
                'conversation_id' => $conversation->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->messages->markAsFailed($message, ['message' => $exception->getMessage()]);
        }
    }
}
