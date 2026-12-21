<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DigitalProduct;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\DigitalSales\DigitalChatSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DigitalQuickSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_sale_records_send_event_once(): void
    {
        config(['event_engine.enabled' => true]);
        Queue::fake();
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true,
            'settings' => ['feature_entitlements' => ['digital_sales' => true]]]);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $department = Department::create(['organization_id' => $org->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'quick-sale-test', 'base_url' => 'https://example.test',
            'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Cliente', 'phone' => '5511999999999']);
        $chat = Conversation::create(['organization_id' => $org->id, 'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id, 'current_department_id' => $department->id, 'status' => 'open', 'origin' => 'whatsapp']);
        $product = DigitalProduct::create(['organization_id' => $org->id, 'name' => 'Apostila',
            'price_cents' => 2500, 'storage_disk' => 'r2', 'storage_path' => 'test/book.pdf', 'size_bytes' => 4, 'is_active' => true]);
        $sales = app(DigitalChatSaleService::class);
        $order = $sales->sellConfirmed($user, $chat, [$product->id], 'quick-sale-key-12345', 'Pix', ['name' => 'Cliente', 'email' => 'original@example.test']);
        $again = $sales->sellConfirmed($user, $chat, [$product->id], 'quick-sale-key-12345', 'Pix', ['name' => 'Cliente', 'email' => 'original@example.test']);
        $this->assertSame($order->id, $again->id);
        $this->assertSame('paid', $order->status);
        $this->assertNotNull($order->access_message_id);
        $this->assertSame(1, ConversationMessage::where('organization_id', $org->id)->where('conversation_id', $chat->id)
            ->where('direction', 'outbound')->count());
        $suggestions = $sales->buyerSuggestions($chat);
        $this->assertNull($suggestions['email']);
        $contact->update(['email' => 'cliente@example.test']);
        $chat->unsetRelation('contact');
        $this->assertSame('cliente@example.test', $sales->buyerSuggestions($chat)['email']);
        ConversationMessage::create([
            'organization_id' => $org->id, 'conversation_id' => $chat->id,
            'department_id' => $department->id, 'direction' => 'inbound', 'sender_type' => 'contact',
            'message_type' => 'text', 'body' => 'Meu e-mail é comprador@example.test', 'status' => 'received',
        ]);
        $suggestions = $sales->buyerSuggestions($chat);
        $this->assertNull($suggestions['email']);
        $this->assertContains('comprador@example.test', $suggestions['emails']);
        $this->assertContains('cliente@example.test', $suggestions['emails']);

        $assisted = $sales->sellConfirmed($user, $chat, [$product->id], 'assisted-sale-key-12345', 'Pix', [
            'name' => 'Cliente confirmado',
            'email' => 'comprador@example.test',
        ]);
        $this->assertSame('comprador@example.test', $assisted->buyer_email);
        $this->assertSame('Cliente confirmado', $assisted->buyer_name);
        $this->assertStringContainsString(route('digital-portal.login', ['organization' => $org->id]),
            ConversationMessage::findOrFail($assisted->access_message_id)->body);
        $this->assertStringNotContainsString('/digital-download/',
            ConversationMessage::findOrFail($assisted->access_message_id)->body);
        $this->assertSame('cliente@example.test', $contact->fresh()->email);

        $this->assertSame(1, DomainEvent::where('organization_id', $org->id)->where('type', 'message.send_requested')
            ->where('deduplication_key', $org->id.':send:'.$order->access_message_id.':0')->count());

        ConversationMessage::whereKey($order->access_message_id)->update(['status' => 'sent']);
        $message = $sales->reissue($user, $chat, $order->id, 'reissue-key-123456');
        $repeated = $sales->reissue($user, $chat, $order->id, 'reissue-key-123456');
        $this->assertSame($message->id, $repeated->id);
        $this->assertStringContainsString(route('digital-portal.login', ['organization' => $org->id]), $message->body);
        $this->assertStringNotContainsString('/digital-download/', $message->body);
        $this->assertSame($message->id, $order->fresh()->access_message_id);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(3, ConversationMessage::where('organization_id', $org->id)
            ->where('conversation_id', $chat->id)->where('direction', 'outbound')->count());
    }
}
