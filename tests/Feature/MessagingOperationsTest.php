<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Operations\MessagingOperationsReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessagingOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_poison_event_is_visible_and_never_auto_skipped(): void
    {
        [$organization, $conversation] = $this->fixture();
        $failed = $this->event($organization, $conversation, 'failed');
        $later = $this->event($organization, $conversation, 'pending');

        $report = app(MessagingOperationsReport::class);
        $this->assertSame(1, $report->counts(15)['blocked_events']);
        $this->assertSame(0, Artisan::call('messaging:status'));
        $this->assertStringContainsString('blocked_events', Artisan::output());
        $this->assertSame(0, Artisan::call('messaging:inspect', ['id' => $failed->id]));
        $this->assertStringContainsString((string) $conversation->id, Artisan::output());
        $this->assertSame(1, Artisan::call('messaging:health'));
        $this->assertSame('pending', $later->fresh()->status);
        $this->assertSame('failed', $failed->fresh()->status);
    }

    public function test_uncertain_report_displays_safe_identifiers_without_message_body_or_secret(): void
    {
        [$organization, $conversation, $instance] = $this->fixture();
        $message = ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'outbound',
            'sender_type' => 'system', 'body' => 'sensitive-body-123', 'status' => 'sending',
            'payload' => ['delivery_uncertain' => true, 'send_error' => ['reason' => 'timeout', 'token' => 'secret-token-123']],
        ]);
        $message->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();

        $this->assertSame(0, Artisan::call('messaging:uncertain'));
        $output = Artisan::output();
        $this->assertStringContainsString((string) $message->id, $output);
        $this->assertStringContainsString('timeout', $output);
        $this->assertStringNotContainsString('sensitive-body-123', $output);
        $this->assertStringNotContainsString('secret-token-123', $output);
        $this->assertSame('sending', $message->fresh()->status);

        $failed = ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'outbound',
            'sender_type' => 'system', 'body' => 'private-failed-body', 'status' => 'failed',
        ]);
        $this->assertSame(0, Artisan::call('messaging:uncertain', ['--include-failed' => true]));
        $this->assertStringContainsString((string) $failed->id, Artisan::output());
        $this->assertStringNotContainsString('private-failed-body', Artisan::output());
    }

    private function fixture(): array
    {
        $organization = Organization::create(['name' => 'Operacao', 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'ops-'.$organization->id,
            'base_url' => 'https://example.test', 'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'phone' => '5511999999999']);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'status' => 'open', 'priority' => 'normal', 'origin' => 'whatsapp']);

        return [$organization, $conversation, $instance];
    }

    private function event(Organization $organization, Conversation $conversation, string $status): DomainEvent
    {
        return DomainEvent::create(['event_id' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'conversation_id' => $conversation->id, 'type' => 'test', 'deduplication_key' => (string) Str::uuid(),
            'payload' => [], 'status' => $status, 'error' => $status === 'failed' ? 'RuntimeException' : null]);
    }
}
