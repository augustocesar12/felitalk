<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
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

    public function test_uncertain_message_requires_explicit_evidence_and_never_resends(): void
    {
        [$organization, $conversation, $instance] = $this->fixture();
        $message = ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'outbound',
            'sender_type' => 'system', 'body' => 'private-body', 'status' => 'sending',
            'payload' => ['delivery_uncertain' => true],
        ]);
        $event = DomainEvent::create([
            'event_id' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'conversation_id' => $conversation->id, 'type' => 'message.send_requested',
            'deduplication_key' => (string) Str::uuid(), 'payload' => ['message_id' => $message->id],
            'status' => 'failed', 'error' => 'ConnectionException',
        ]);

        $options = ['id' => $event->id, 'outcome' => 'delivered', '--operator' => 'ops@example.test',
            '--evidence' => 'INC-2026-001', '--external-id' => 'provider-message-123'];
        $this->assertSame(1, Artisan::call('messaging:reconcile', $options));
        $this->assertSame('sending', $message->fresh()->status);
        $this->assertSame(0, Artisan::call('messaging:reconcile', $options + ['--confirm' => true]));
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame('provider-message-123', $message->fresh()->external_message_id);
        $this->assertFalse($message->fresh()->payload['delivery_uncertain']);
        $this->assertSame('completed', $event->fresh()->status);
        $this->assertDatabaseHas('platform_audit_logs', [
            'organization_id' => $organization->id, 'action' => 'messaging.uncertain_reconciled',
        ]);
        $this->assertSame(1, PlatformAuditLog::count());
        $this->assertSame(1, Artisan::call('messaging:reconcile', $options + ['--confirm' => true]));
        $this->assertDatabaseCount('conversation_messages', 1);
    }

    public function test_not_sent_reconciliation_requires_matching_tenant_and_never_queues_retry(): void
    {
        [$organization, $conversation, $instance] = $this->fixture();
        $message = ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'outbound',
            'sender_type' => 'system', 'body' => 'private-body', 'status' => 'sending',
            'payload' => ['delivery_uncertain' => true],
        ]);
        $event = DomainEvent::create([
            'event_id' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'conversation_id' => $conversation->id, 'type' => 'message.send_requested',
            'deduplication_key' => (string) Str::uuid(), 'payload' => ['message_id' => $message->id],
            'status' => 'failed', 'error' => 'ConnectionException',
        ]);
        $options = ['id' => $event->id, 'outcome' => 'not_sent', '--operator' => 'ops@example.test',
            '--evidence' => 'INC-2026-002', '--confirm' => true];

        $otherOrganization = Organization::create(['name' => 'Outra', 'is_active' => true]);
        $message->forceFill(['organization_id' => $otherOrganization->id])->save();
        $this->assertSame(1, Artisan::call('messaging:reconcile', $options));
        $this->assertSame('failed', $event->fresh()->status);
        $message->forceFill(['organization_id' => $organization->id])->save();

        $this->assertSame(0, Artisan::call('messaging:reconcile', $options));
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertFalse($message->fresh()->payload['delivery_uncertain']);
        $this->assertNull($message->fresh()->external_message_id);
        $this->assertSame('completed', $event->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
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
