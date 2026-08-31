<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\EventSector;
use App\Models\EventTable;
use App\Models\EventTableLock;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Events\EventCartService;
use App\Services\Events\EventPaymentLifecycleService;
use App\Services\Events\EventSalesFlowService;
use App\Services\Events\EventTableAllocator;
use App\Services\Payments\PaymentFlowService;
use App\Services\WhatsApp\DepartmentSelectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class EventTableSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_simple_allocation_uses_first_consecutive_tables(): void
    {
        [$conversation, $event, $sector] = $this->scenario([14, 15, 16, 17]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        $item = app(EventTableAllocator::class)->allocate($cart, $sector, 2);
        $this->assertSame(['O-014', 'O-015'], $item->tables->pluck('number')->all());
    }

    public function test_gap_is_reused_for_single_table(): void
    {
        [$conversation, $event, $sector, $tables] = $this->scenario([14, 15, 16, 17]);
        $tables->firstWhere('sequence', 14)->update(['is_blocked' => true]);
        $tables->firstWhere('sequence', 16)->update(['is_blocked' => true]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        $item = app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $this->assertSame(['O-015'], $item->tables->pluck('number')->all());
    }

    public function test_allocator_prefers_a_large_consecutive_block(): void
    {
        [$conversation, $event, $sector] = $this->scenario([15, 17, 18, 19]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        $item = app(EventTableAllocator::class)->allocate($cart, $sector, 3);
        $this->assertSame(['O-017', 'O-018', 'O-019'], $item->tables->pluck('number')->all());
    }

    public function test_expired_lock_becomes_eligible_again(): void
    {
        [$conversation, $event, $sector, $tables] = $this->scenario([15]);
        $oldCart = EventCart::query()->create(['organization_id' => $conversation->organization_id, 'event_id' => $event->id, 'conversation_id' => $conversation->id, 'department_id' => $conversation->current_department_id, 'contact_id' => $conversation->contact_id, 'status' => 'expired', 'expires_at' => now()->subMinute()]);
        EventTableLock::query()->create(['organization_id' => $conversation->organization_id, 'event_id' => $event->id, 'event_table_id' => $tables->first()->id, 'event_cart_id' => $oldCart->id, 'conversation_id' => $conversation->id, 'department_id' => $conversation->current_department_id, 'status' => 'active', 'locked_at' => now()->subHour(), 'expires_at' => now()->subMinute()]);
        $newConversation = $this->anotherConversation($conversation);
        $cart = app(EventCartService::class)->findOrCreate($newConversation, $event);
        $item = app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $this->assertSame('O-015', $item->tables->first()->number);
        $this->assertDatabaseHas('event_table_locks', ['event_cart_id' => $oldCart->id, 'status' => 'released']);
    }

    public function test_due_cart_expiration_notifies_customer_and_closes_conversation(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart->update(['expires_at' => now()->subMinute()]);
        $cart->locks()->update(['expires_at' => now()->subMinute()]);
        $conversation->update([
            'metadata' => array_merge($conversation->metadata ?? [], [
                'event_sales_flow_active' => true,
                'event_sales_flow_step' => 'cart_action',
                'event_sales_flow_data' => ['event_cart_id' => $cart->id],
                'payment_flow_active' => true,
                'payment_flow_step' => 'review',
            ]),
        ]);

        Http::fake([
            'https://example.test/message/sendText/*' => Http::response([
                'key' => ['id' => 'event-cart-expired-message'],
            ], 200),
        ]);

        $this->assertSame(1, app(EventCartService::class)->expireDue());

        $this->assertSame(EventCart::STATUS_EXPIRED, $cart->fresh()->status);
        $this->assertDatabaseHas('event_table_locks', [
            'event_cart_id' => $cart->id,
            'status' => EventTableLock::STATUS_RELEASED,
            'release_reason' => 'expired',
        ]);

        $conversation->refresh();
        $this->assertSame('closed', $conversation->status);
        $this->assertNotNull($conversation->closed_at);
        $this->assertStringContainsString('Seu carrinho expirou', (string) $conversation->last_message);
        $this->assertFalse((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertSame($cart->id, $conversation->metadata['event_cart_expired_id'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'status' => 'sent',
            'body' => 'Seu carrinho expirou e as mesas reservadas foram liberadas. Este atendimento foi encerrado. Se ainda desejar comprar, envie uma nova mensagem para iniciar novamente.',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.closed',
        ]);
    }

    public function test_only_one_contender_gets_the_last_table(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cartA = app(EventCartService::class)->findOrCreate($conversation, $event);
        $cartB = app(EventCartService::class)->findOrCreate($this->anotherConversation($conversation), $event);
        app(EventTableAllocator::class)->allocate($cartA, $sector, 1);
        $this->expectException(RuntimeException::class);
        app(EventTableAllocator::class)->allocate($cartB, $sector, 1);
    }

    public function test_multi_sector_items_share_one_cart_and_cancel_releases_all(): void
    {
        [$conversation, $event, $gold] = $this->scenario([1, 2]);
        $silver = EventSector::query()->create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'name' => 'Prata', 'code' => 'P', 'price' => 45000, 'capacity_per_table' => 6, 'sequence' => 2, 'is_active' => true]);
        foreach ([31, 32, 33] as $sequence) {
            EventTable::query()->create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'sector_id' => $silver->id, 'number' => 'P-'.$sequence, 'sequence' => $sequence, 'capacity' => 6]);
        }
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $gold, 2);
        app(EventTableAllocator::class)->allocate($cart, $silver, 3);
        $this->assertSame(2, $cart->items()->where('status', 'active')->count());
        $this->assertSame(255000, $cart->fresh()->total_amount);
        app(EventCartService::class)->cancel($cart);
        $this->assertSame(0, $cart->locks()->whereIn('status', ['active', 'awaiting_payment'])->count());
    }

    public function test_pix_keeps_tables_locked_and_duplicate_paid_webhook_sells_once(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create(['organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id, 'department_id' => $conversation->current_department_id, 'contact_id' => $conversation->contact_id, 'source' => 'event_table_sale', 'event_cart_id' => $cart->id, 'provider' => 'abacatepay', 'status' => 'pending', 'amount' => 60000, 'currency' => 'BRL', 'quantity' => 1, 'provider_payment_id' => 'pay-event-1', 'external_reference' => 'event-1', 'expires_at' => now()->addHour()]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        $this->assertNull($sector->tables()->first()->sold_at);
        $this->assertSame('awaiting_payment', $cart->fresh()->status);
        $this->assertTrue(app(EventPaymentLifecycleService::class)->markPaid($payment, ['event' => 'paid']));
        $this->assertFalse(app(EventPaymentLifecycleService::class)->markPaid($payment->fresh(), ['event' => 'paid']));
        $this->assertSame($payment->id, $sector->tables()->first()->sold_payment_id);
        $this->assertSame('completed', $cart->fresh()->status);
        $this->assertSame(1, EventTable::query()->where('sold_payment_id', $payment->id)->count());
    }

    public function test_unsigned_sandbox_replay_is_accepted_after_secret_validation(): void
    {
        [$conversation] = $this->scenario([1]);
        $conversation->currentDepartment->update([
            'payment_settings' => array_merge($conversation->currentDepartment->payment_settings ?? [], [
                'environment' => 'sandbox',
                'webhook_secret' => 'abcdefghijklmnopqrstuvwxyzABCDEF',
            ]),
        ]);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'provider' => 'abacatepay',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'provider_payment_id' => 'pix_sandbox_replay',
            'external_reference' => 'sandbox-replay',
        ]);

        $this->mock(PaymentFlowService::class)
            ->shouldReceive('markPaymentAsPaid')
            ->once();

        $this->postJson('/webhooks/abacatepay/abcdefghijklmnopqrstuvwxyzABCDEF', [
            'type' => 'transparent.completed',
            'devMode' => 'true',
            'data' => [
                'transparent' => [
                    'id' => $payment->provider_payment_id,
                    'status' => 'PAID',
                ],
            ],
        ])->assertOk()->assertJson([
            'success' => true,
            'payment_id' => $payment->id,
            'signature_validation' => 'skipped_for_sandbox_replay',
        ]);
    }

    public function test_expired_payment_releases_tables_immediately(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create(['organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id, 'department_id' => $conversation->current_department_id, 'contact_id' => $conversation->contact_id, 'source' => 'event_table_sale', 'event_cart_id' => $cart->id, 'provider' => 'pagbank', 'status' => 'pending', 'amount' => 60000, 'currency' => 'BRL', 'quantity' => 1, 'provider_payment_id' => 'expired-event-1', 'expires_at' => now()->addHour()]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        app(EventPaymentLifecycleService::class)->markInactive($payment, 'expired', ['status' => 'EXPIRED']);
        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('expired', $cart->fresh()->status);
        $this->assertSame(0, $cart->locks()->whereIn('status', ['active', 'awaiting_payment'])->count());
        $this->assertNull($sector->tables()->first()->sold_payment_id);
    }

    public function test_declined_payment_preserves_reservation_and_allows_cart_changes(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1, 2]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'provider_payment_id' => 'declined-event-1',
            'expires_at' => now()->addHour(),
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);

        $messageNumber = 0;
        Http::fake([
            'https://example.test/message/sendText/*' => function () use (&$messageNumber) {
                $messageNumber++;

                return Http::response(['key' => ['id' => 'declined-flow-'.$messageNumber]], 200);
            },
        ]);

        app(PaymentFlowService::class)->markPaymentAsInactive($payment, 'failed', ['status' => 'DECLINED']);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(EventCart::STATUS_OPEN, $cart->fresh()->status);
        $this->assertDatabaseHas('event_table_locks', [
            'event_cart_id' => $cart->id,
            'status' => EventTableLock::STATUS_ACTIVE,
        ]);
        $conversation->refresh();
        $this->assertTrue((bool) ($conversation->metadata['payment_recovery_active'] ?? false));

        $inbound = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => '2',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->assertTrue(app(PaymentFlowService::class)->handleIncomingMessage($conversation, $inbound));
        $conversation->refresh();
        $this->assertFalse((bool) ($conversation->metadata['payment_recovery_active'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertSame('cart_action', $conversation->metadata['event_sales_flow_step'] ?? null);
    }

    public function test_restarting_automation_with_pending_order_offers_existing_pix_actions(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'pending-existing-order',
            'pix_copy_paste' => 'PIX-COPIA-E-COLA-ATUAL',
            'expires_at' => now()->addHour(),
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);

        $messageNumber = 0;
        Http::fake([
            'https://example.test/message/sendText/*' => function () use (&$messageNumber) {
                $messageNumber++;

                return Http::response(['key' => ['id' => 'existing-payment-'.$messageNumber]], 200);
            },
        ]);

        $result = app(EventSalesFlowService::class)->start($conversation->fresh());

        $this->assertSame('Pedido existente identificado e apresentado ao cliente.', $result);
        $conversation->refresh();
        $this->assertTrue((bool) ($conversation->metadata['existing_payment_action_active'] ?? false));
        $this->assertSame($payment->id, $conversation->metadata['existing_payment_id'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => "Encontrei um pedido aguardando pagamento no valor de R$ 600,00, reservado ate {$cart->expires_at->format('d/m/Y H:i')}.\n\nO que deseja fazer?\n1. Reenviar o PIX atual\n2. Gerar um novo PIX\n3. Alterar o carrinho\n4. Cancelar o pedido",
        ]);

        $inbound = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => '1',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->assertTrue(app(PaymentFlowService::class)->handleIncomingMessage($conversation, $inbound));
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => 'PIX-COPIA-E-COLA-ATUAL',
        ]);
    }

    public function test_operator_cancel_notifies_customer_and_resets_automation_state(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $previousPayment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'failed',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'previous-failed-order',
            'expires_at' => now()->addHour(),
        ]);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'operator-canceled-order',
            'expires_at' => now()->addHour(),
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        $conversation->update(['metadata' => [
            'event_sales_flow_active' => true,
            'payment_flow_active' => true,
            'existing_payment_action_active' => true,
            'existing_payment_id' => $payment->id,
        ]]);

        Http::fake([
            'https://example.test/message/sendText/*' => Http::response([
                'key' => ['id' => 'operator-cart-cancel-message'],
            ], 200),
        ]);
        $admin = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->post(route('events.carts.cancel', [$event, $cart]))
            ->assertRedirect();

        $this->assertSame(EventCart::STATUS_CANCELED, $cart->fresh()->status);
        $this->assertSame('failed', $previousPayment->fresh()->status);
        $this->assertSame('canceled', $payment->fresh()->status);
        $this->assertDatabaseHas('event_table_locks', [
            'event_cart_id' => $cart->id,
            'status' => EventTableLock::STATUS_RELEASED,
            'release_reason' => 'administrative_cancel',
        ]);
        $conversation->refresh();
        $this->assertFalse((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['existing_payment_action_active'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['canceled_purchase_action_active'] ?? false));
        $this->assertSame($cart->id, $conversation->metadata['administrative_cart_canceled_id'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'status' => 'sent',
            'body' => "Seu pedido foi cancelado pelo atendimento e as mesas foram liberadas. O PIX anterior nao deve mais ser pago.\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento",
        ]);
    }

    public function test_paid_event_payment_sends_receipt_and_no_closes_conversation(): void
    {
        Storage::fake('local');
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'provider_payment_id' => 'paid-event-post-flow',
            'expires_at' => now()->addHour(),
            'payer_snapshot' => ['payer_name' => 'Cliente', 'email' => 'cliente@example.test', 'cpf' => '52998224725'],
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);

        $textNumber = 0;
        Http::fake([
            'https://example.test/message/sendText/*' => function () use (&$textNumber) {
                $textNumber++;

                return Http::response(['key' => ['id' => 'paid-post-text-'.$textNumber]], 200);
            },
            'https://example.test/message/sendMedia/*' => Http::response(['key' => ['id' => 'paid-post-receipt']], 200),
        ]);

        app(PaymentFlowService::class)->markPaymentAsPaid($payment, ['status' => 'PAID']);

        $conversation->refresh();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertTrue((bool) ($conversation->metadata['post_payment_purchase_active'] ?? false));
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'message_type' => 'document',
            'body' => 'Comprovante de pagamento',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => "Deseja comprar mais alguma coisa?\n1. Sim\n2. Nao",
        ]);

        $inbound = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'nao',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->assertTrue(app(PaymentFlowService::class)->handleIncomingMessage($conversation, $inbound));
        $this->assertSame('closed', $conversation->fresh()->status);
    }

    public function test_post_payment_yes_restarts_event_sales_automation(): void
    {
        [$conversation] = $this->scenario([1]);
        $conversation->update(['metadata' => ['post_payment_purchase_active' => true, 'post_payment_payment_id' => 10]]);
        Http::fake([
            'https://example.test/message/sendText/*' => Http::response(['key' => ['id' => 'post-payment-restart']], 200),
        ]);
        $inbound = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'sim',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->assertTrue(app(PaymentFlowService::class)->handleIncomingMessage($conversation, $inbound));
        $conversation->refresh();
        $this->assertTrue((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertSame('event_selection', $conversation->metadata['event_sales_flow_step'] ?? null);
        $this->assertFalse((bool) ($conversation->metadata['post_payment_purchase_active'] ?? false));
    }

    public function test_customer_cancel_can_restart_event_automation_with_greeting(): void
    {
        [$conversation] = $this->scenario([1]);
        $messageNumber = 0;
        Http::fake(function () use (&$messageNumber) {
            $messageNumber++;

            return Http::response(['key' => ['id' => 'cancel-restart-'.$messageNumber]], 200);
        });
        $flow = app(EventSalesFlowService::class);
        $flow->start($conversation);
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '1']));
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '1']));
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '1']));
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '4']));

        $conversation->refresh();
        $this->assertTrue((bool) ($conversation->metadata['canceled_purchase_action_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['event_sales_handoff_to_human'] ?? false));
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => "Compra cancelada. As mesas foram liberadas.\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento",
        ]);

        $this->assertTrue(app(PaymentFlowService::class)->handleIncomingMessage(
            $conversation,
            new ConversationMessage(['body' => 'oi'])
        ));

        $conversation->refresh();
        $this->assertFalse((bool) ($conversation->metadata['canceled_purchase_action_active'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertSame('event_selection', $conversation->metadata['event_sales_flow_step'] ?? null);
    }

    public function test_customer_cancel_can_close_conversation(): void
    {
        [$conversation] = $this->scenario([1]);
        $messageNumber = 0;
        Http::fake(function () use (&$messageNumber) {
            $messageNumber++;

            return Http::response(['key' => ['id' => 'cancel-close-'.$messageNumber]], 200);
        });
        $payments = app(PaymentFlowService::class);
        $payments->promptAfterPurchaseCancellation($conversation);

        $this->assertTrue($payments->handleIncomingMessage(
            $conversation->fresh(),
            new ConversationMessage(['body' => '2'])
        ));

        $conversation->refresh();
        $this->assertSame('closed', $conversation->status);
        $this->assertNotNull($conversation->closed_at);
        $this->assertFalse((bool) ($conversation->metadata['canceled_purchase_action_active'] ?? false));
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.closed',
            'description' => 'Atendimento encerrado automaticamente apos o cancelamento da compra.',
        ]);
    }

    public function test_department_without_feature_cannot_start_direct_endpoint_command(): void
    {
        [$conversation] = $this->scenario([1]);
        $conversation->currentDepartment->update(['event_table_sales_enabled' => false]);
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($user)->postJson(route('conversations.messages.store', $conversation), ['body' => '/vendermesas'])->assertStatus(403);
    }

    public function test_whatsapp_guided_flow_selects_event_sector_and_quantity(): void
    {
        [$conversation] = $this->scenario([1, 2, 3]);
        $messageNumber = 0;
        Http::fake(function () use (&$messageNumber) {
            $messageNumber++;

            return Http::response(['key' => ['id' => 'message-'.$messageNumber]], 200);
        });
        $flow = app(EventSalesFlowService::class);
        $flow->start($conversation);
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '1']));
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '1']));
        $flow->handleIncomingMessage($conversation->fresh(), new ConversationMessage(['body' => '2']));
        $cart = EventCart::query()->where('conversation_id', $conversation->id)->firstOrFail();
        $this->assertSame('open', $cart->status);
        $this->assertSame(2, $cart->items()->where('status', 'active')->sum('quantity'));
        $this->assertSame(['O-001', 'O-002'], $cart->items()->first()->tables->pluck('number')->all());
    }

    public function test_keyword_routing_starts_event_sales_flow_immediately(): void
    {
        [$conversation] = $this->scenario([1, 2, 3]);
        config()->set('services.evolution_go.webhook_secret', 'test-webhook-secret');

        $eventDepartment = $conversation->currentDepartment;
        $eventDepartment->update(['is_default' => false, 'is_public_entry' => true]);
        $originDepartment = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'is_public_entry' => true,
        ]);
        $conversation->update(['current_department_id' => $originDepartment->id]);
        $conversation->whatsappInstance->update([
            'settings' => [
                'keyword_routing_enabled' => true,
                'keyword_routing_rules' => 'evento, mesa => Eventos',
            ],
        ]);

        Http::fake(fn () => Http::response(['key' => ['id' => 'event-flow-route-1']], 200));

        $this->postJson('/webhooks/evolution-go', [
            'instance' => $conversation->whatsappInstance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'event-route-inbound-1',
                    'remoteJid' => $conversation->contact->phone.'@s.whatsapp.net',
                    'fromMe' => false,
                ],
                'pushName' => 'Cliente',
                'message' => ['conversation' => 'Quero comprar uma mesa para o evento.'],
            ],
        ], ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk();

        $conversation->refresh();
        $this->assertSame($eventDepartment->id, $conversation->current_department_id);
        $this->assertTrue((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $guideMessage = $conversation->messages()->where('direction', 'outbound')->latest('id')->firstOrFail();
        $this->assertStringContainsString('Eventos disponiveis:', $guideMessage->body);
        $this->assertStringContainsString('1. Jantar', $guideMessage->body);
    }

    public function test_selecting_event_department_clears_stale_flow_state_and_starts_table_sales(): void
    {
        [$conversation] = $this->scenario([1]);
        $conversation->currentDepartment->update(['is_public_entry' => true]);
        $conversation->update(['metadata' => [
            'awaiting_department_selection' => true,
            'department_selection_prompted_at' => now()->subMinute()->toISOString(),
            'event_sales_handoff_to_human' => true,
            'payment_flow_active' => true,
            'payment_flow_step' => 'review',
            'payment_flow_data' => ['stale' => true],
        ]]);
        $messageNumber = 0;
        Http::fake(function () use (&$messageNumber) {
            $messageNumber++;

            return Http::response(['key' => ['id' => 'department-event-flow-'.$messageNumber]], 200);
        });

        $handled = app(DepartmentSelectionService::class)->handleIncomingMessage(
            $conversation->fresh(),
            new ConversationMessage([
                'body' => '1',
                'contact_phone' => $conversation->contact->phone,
            ])
        );

        $this->assertTrue($handled);
        $conversation->refresh();
        $this->assertFalse((bool) ($conversation->metadata['event_sales_handoff_to_human'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['event_sales_flow_active'] ?? false));
        $this->assertSame('event_selection', $conversation->metadata['event_sales_flow_step'] ?? null);
        $guideMessage = $conversation->messages()->where('body', 'like', 'Eventos disponiveis:%')->latest('id')->firstOrFail();
        $this->assertStringContainsString('1. Jantar', $guideMessage->body);
    }

    public function test_admin_panel_renders_event_map(): void
    {
        [$conversation, $event] = $this->scenario([1]);
        $admin = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('events.show', $event))->assertOk()->assertSee('Jantar')->assertSee('O-001');
    }

    public function test_sold_table_modal_displays_buyer_payment_details(): void
    {
        [$conversation, $event, $sector] = $this->scenario([1]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'sold-table-details',
            'expires_at' => now()->addHour(),
            'payer_snapshot' => [
                'payer_name' => 'Maria Compradora',
                'phone' => '5517999991234',
            ],
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        app(EventPaymentLifecycleService::class)->markPaid($payment, ['status' => 'PAID']);
        $soldAt = $sector->tables()->firstOrFail()->sold_at;
        $admin = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Detalhes da venda')
            ->assertSee('Maria Compradora')
            ->assertSee('5517999991234')
            ->assertSee($soldAt->format('d/m/Y H:i'))
            ->assertSee('R$ 600,00');
    }

    public function test_pagbank_canceled_webhook_reverses_paid_event_sale_and_notifies_customer_once(): void
    {
        Storage::fake('local');
        [$conversation, $event, $sector] = $this->scenario([1]);
        $department = Department::query()->findOrFail($conversation->current_department_id);
        $department->update([
            'payment_provider' => 'pagbank',
            'payment_settings' => array_merge($department->payment_settings ?? [], [
                'webhook_secret' => 'pagbank-cancel-secret',
            ]),
        ]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'ORDE_CANCELED_AFTER_PAID',
            'external_reference' => 'event-cart-'.$cart->id,
            'expires_at' => now()->addHour(),
            'provider_payload' => [],
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        app(EventPaymentLifecycleService::class)->markPaid($payment, ['charges' => [['status' => 'PAID']]]);
        $table = $sector->tables()->firstOrFail();
        $this->assertSame($payment->id, $table->fresh()->sold_payment_id);

        Http::fake([
            'https://example.test/message/sendText/*' => Http::response([
                'key' => ['id' => 'pagbank-canceled-message'],
            ], 200),
        ]);
        $payload = [
            'id' => 'ORDE_CANCELED_AFTER_PAID',
            'reference_id' => 'event-cart-'.$cart->id,
            'charges' => [[
                'id' => 'CHAR_CANCELED_AFTER_PAID',
                'status' => 'CANCELED',
            ]],
        ];

        $this->postJson('/webhooks/pagbank?secret=pagbank-cancel-secret', $payload)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame(EventCart::STATUS_CANCELED, $cart->fresh()->status);
        $this->assertNull($cart->fresh()->completed_at);
        $this->assertNull($table->fresh()->sold_payment_id);
        $this->assertNull($table->fresh()->sold_at);
        $this->assertDatabaseHas('event_table_locks', [
            'event_cart_id' => $cart->id,
            'status' => EventTableLock::STATUS_RELEASED,
            'release_reason' => 'payment_refunded_by_provider',
        ]);
        $conversation->refresh();
        $this->assertSame('waiting', $conversation->status);
        $this->assertTrue((bool) ($conversation->metadata['canceled_purchase_action_active'] ?? false));
        $body = "O pagamento foi cancelado ou estornado no PagBank. O pedido foi cancelado e as mesas foram liberadas.\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento";
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => $body,
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'event.payment.refunded',
        ]);
        $messageCount = ConversationMessage::query()->where('conversation_id', $conversation->id)->where('body', $body)->count();

        $this->postJson('/webhooks/pagbank?secret=pagbank-cancel-secret', $payload)->assertOk();

        $this->assertSame($messageCount, ConversationMessage::query()->where('conversation_id', $conversation->id)->where('body', $body)->count());
        $homologation = $payment->fresh()->provider_payload['local_homologation'] ?? [];
        $canceledArtifact = collect($homologation['webhooks'] ?? [])
            ->filter(fn ($artifact) => ($artifact['status'] ?? null) === 'CANCELED')
            ->last();
        $this->assertNotNull($canceledArtifact);
        Storage::disk('local')->assertExists($canceledArtifact['request_path']);
        Storage::disk('local')->assertExists($canceledArtifact['response_path']);
    }

    public function test_pagbank_canceled_webhook_cancels_pending_cart_and_releases_reservation(): void
    {
        Storage::fake('local');
        [$conversation, $event, $sector] = $this->scenario([1]);
        $department = Department::query()->findOrFail($conversation->current_department_id);
        $department->update([
            'payment_provider' => 'pagbank',
            'payment_settings' => array_merge($department->payment_settings ?? [], [
                'webhook_secret' => 'pagbank-pending-cancel-secret',
            ]),
        ]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event);
        app(EventTableAllocator::class)->allocate($cart, $sector, 1);
        $cart = app(EventPaymentLifecycleService::class)->beginCheckout($cart);
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'contact_id' => $conversation->contact_id,
            'source' => 'event_table_sale',
            'event_cart_id' => $cart->id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 60000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'ORDE_PENDING_CANCELED',
            'external_reference' => 'event-cart-'.$cart->id,
            'expires_at' => now()->addHour(),
            'provider_payload' => [],
        ]);
        app(EventPaymentLifecycleService::class)->markAwaitingPayment($cart, $payment);
        Http::fake([
            'https://example.test/message/sendText/*' => Http::response([
                'key' => ['id' => 'pagbank-pending-canceled-message'],
            ], 200),
        ]);

        $this->postJson('/webhooks/pagbank?secret=pagbank-pending-cancel-secret', [
            'id' => 'ORDE_PENDING_CANCELED',
            'reference_id' => 'event-cart-'.$cart->id,
            'charges' => [['status' => 'CANCELED']],
        ])->assertOk();

        $this->assertSame('canceled', $payment->fresh()->status);
        $this->assertSame(EventCart::STATUS_CANCELED, $cart->fresh()->status);
        $this->assertDatabaseHas('event_table_locks', [
            'event_cart_id' => $cart->id,
            'status' => EventTableLock::STATUS_RELEASED,
            'release_reason' => 'payment_canceled',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "O pedido foi cancelado no PagBank e as mesas foram liberadas. O PIX anterior não deve mais ser pago.\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento",
        ]);
        $this->assertTrue((bool) ($conversation->fresh()->metadata['canceled_purchase_action_active'] ?? false));
    }

    private function scenario(array $sequences): array
    {
        $organization = Organization::query()->create(['name' => 'Organizacao', 'timezone' => 'America/Sao_Paulo', 'is_active' => true]);
        $department = Department::query()->create(['organization_id' => $organization->id, 'name' => 'Eventos', 'slug' => 'eventos', 'is_default' => true, 'is_active' => true, 'event_table_sales_enabled' => true, 'payment_enabled' => true, 'payment_provider' => 'abacatepay', 'payment_settings' => ['api_key' => 'test', 'webhook_secret' => 'secret', 'expires_in' => 3600, 'last_test_status' => 'success', 'validated_at' => now()->toISOString()]]);
        $instance = WhatsappInstance::query()->create(['organization_id' => $organization->id, 'name' => 'WhatsApp', 'provider' => 'evolution_go', 'instance_key' => 'events-'.$organization->id, 'base_url' => 'https://example.test', 'api_key' => 'secret', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::query()->create(['organization_id' => $organization->id, 'name' => 'Cliente', 'phone' => '5511999999999']);
        $conversation = Conversation::query()->create(['organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id, 'contact_id' => $contact->id, 'current_department_id' => $department->id, 'status' => 'waiting', 'priority' => 'normal', 'origin' => 'whatsapp']);
        $event = Event::query()->create(['organization_id' => $organization->id, 'name' => 'Jantar', 'location' => 'Salao', 'starts_at' => now()->addMonth(), 'sales_start_at' => now()->subHour(), 'sales_end_at' => now()->addWeek(), 'status' => 'active', 'lock_minutes' => 60, 'allocation_strategy' => 'contiguous_preferred', 'allow_split_tables' => true, 'available_to_all_enabled_departments' => true]);
        $sector = EventSector::query()->create(['organization_id' => $organization->id, 'event_id' => $event->id, 'name' => 'Ouro', 'code' => 'O', 'price' => 60000, 'capacity_per_table' => 6, 'sequence' => 1, 'is_active' => true]);
        $tables = collect($sequences)->map(fn ($sequence) => EventTable::query()->create(['organization_id' => $organization->id, 'event_id' => $event->id, 'sector_id' => $sector->id, 'number' => 'O-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT), 'sequence' => $sequence, 'capacity' => 6]));

        return [$conversation, $event, $sector, $tables];
    }

    private function anotherConversation(Conversation $base): Conversation
    {
        $contact = Contact::query()->create(['organization_id' => $base->organization_id, 'name' => 'Outro cliente', 'phone' => '55118888'.str_pad((string) Contact::query()->count(), 5, '0', STR_PAD_LEFT)]);

        return Conversation::query()->create(['organization_id' => $base->organization_id, 'whatsapp_instance_id' => $base->whatsapp_instance_id, 'contact_id' => $contact->id, 'current_department_id' => $base->current_department_id, 'status' => 'waiting', 'priority' => 'normal', 'origin' => 'whatsapp']);
    }
}
