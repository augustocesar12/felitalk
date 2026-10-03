<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\CustomerUsageMetricsService;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerUsageMetricsServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_messages_use_canonical_timestamps_daily_aggregation_period_and_tenant_isolation(): void
    {
        Carbon::setTestNow('2026-10-03 12:00:00');
        [$organization, $conversation, $instance] = $this->messagingTenant('Metrics');
        [$other, $otherConversation, $otherInstance] = $this->messagingTenant('Other');

        $this->message($organization->id, $conversation, $instance, 'inbound', now()->subDays(20), null, now()->subDay());
        $this->message($organization->id, $conversation, $instance, 'outbound', now()->subDays(20), now()->subDays(2), null);
        $this->message($organization->id, $conversation, $instance, 'inbound', now()->subDays(3), null, null);
        $this->message($organization->id, $conversation, $instance, 'outbound', now()->subDays(3), null, null);
        $this->message($organization->id, $conversation, $instance, 'inbound', now()->subDay(), null, now()->subDays(8));
        $this->message($other->id, $otherConversation, $otherInstance, 'inbound', now()->subDay(), null, now()->subDay());

        $service = app(CustomerUsageMetricsService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $metrics = $service->messages($organization->id, $service->period('7d'));
        $messageQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'conversation_messages'));

        $this->assertCount(1, $messageQueries);
        $this->assertSame(2, $metrics['received']);
        $this->assertSame(2, $metrics['sent']);
        $this->assertSame(4, $metrics['total']);
        $this->assertCount(7, $metrics['points']);
        $fallbackDay = collect($metrics['points'])->firstWhere('date', '2026-09-30');
        $this->assertSame(['sent' => 1, 'received' => 1], ['sent' => $fallbackDay['sent'], 'received' => $fallbackDay['received']]);
        $this->assertSame(1, collect($metrics['points'])->firstWhere('date', '2026-10-02')['received']);
        $this->assertSame(1, collect($metrics['points'])->firstWhere('date', '2026-10-01')['sent']);
    }

    public function test_current_usage_counts_active_users_departments_and_enabled_provisioned_channels(): void
    {
        [$organization] = $this->tenant('Usage');
        [$other] = $this->tenant('Other usage');
        User::factory()->create(['organization_id' => $organization->id, 'is_active' => true, 'role' => User::ROLE_ATTENDANT]);
        User::factory()->create(['organization_id' => $organization->id, 'is_active' => false, 'role' => User::ROLE_ATTENDANT]);
        User::factory()->create(['organization_id' => $other->id, 'is_active' => true, 'role' => User::ROLE_ATTENDANT]);
        Department::query()->create(['organization_id' => $organization->id, 'name' => 'Active', 'slug' => 'active', 'is_active' => true]);
        Department::query()->create(['organization_id' => $organization->id, 'name' => 'Inactive', 'slug' => 'inactive', 'is_active' => false]);
        Department::query()->create(['organization_id' => $other->id, 'name' => 'Other', 'slug' => 'other', 'is_active' => true]);
        $this->channelInstance($organization, 'connected', true, 'connected');
        $this->channelInstance($organization, 'disconnected', true, 'disconnected');
        $this->channelInstance($organization, 'disabled', false, 'connected');
        $this->channelInstance($other, 'other', true, 'connected');

        $usage = app(CustomerUsageMetricsService::class)->currentUsage($organization->id);

        $this->assertSame(2, $usage['users']['used']); // tenant admin + active attendant
        $this->assertSame(1, $usage['departments']['used']);
        $this->assertSame(['used' => 2, 'connected' => 1, 'attention' => 1, 'disabled' => 1], $usage['channels']);
    }

    public function test_storage_returns_real_operational_snapshot_and_percentage(): void
    {
        [$organization] = $this->tenant('Storage');
        app()->bind(StorageQuotaResolver::class, fn () => new class implements StorageQuotaResolver
        {
            public function quotaBytes(Organization $organization): int
            {
                return 1000;
            }
        });
        app(StorageQuotaService::class)->reconcile($organization->id, 400);

        $storage = app(CustomerUsageMetricsService::class)->storage($organization->id);

        $this->assertSame(400, $storage['occupied_bytes']);
        $this->assertSame(1000, $storage['quota_bytes']);
        $this->assertSame(600, $storage['available_bytes']);
        $this->assertSame(40, $storage['percent']);
        $this->assertSame('normal', $storage['status']);
    }

    public function test_ai_usage_aggregates_more_than_two_hundred_rows_by_feature_and_model_with_tenant_and_period_isolation(): void
    {
        Carbon::setTestNow('2026-10-03 12:00:00');
        [$organization] = $this->tenant('AI');
        [$other] = $this->tenant('Other AI');
        $rows = [];

        for ($index = 0; $index < 201; $index++) {
            $rows[] = $this->usageRow($organization->id, 'ai_summary', 'model-a', 1, 2, 3, 0.000001, now()->subDay());
        }
        for ($index = 0; $index < 4; $index++) {
            $rows[] = $this->usageRow($organization->id, 'ai_intent', 'model-b', 1, 2, 3, 0, now()->subDays(2));
        }
        $rows[] = $this->usageRow($organization->id, 'attachment_ocr', 'model-c', 100, 100, 200, 2, now()->subDays(40));
        $rows[] = $this->usageRow($other->id, 'ai_summary', 'model-a', 100, 100, 200, 2, now()->subDay());
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('api_usage_logs')->insert($chunk);
        }

        $service = app(CustomerUsageMetricsService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $usage = $service->aiUsage($organization->id, $service->period('30d'));
        $usageQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'api_usage_logs'));

        $this->assertCount(3, $usageQueries);
        $this->assertSame(205, $usage['calls']);
        $this->assertSame(205, $usage['input_tokens']);
        $this->assertSame(410, $usage['output_tokens']);
        $this->assertSame(615, $usage['total_tokens']);
        $this->assertEqualsWithDelta(0.000201, $usage['estimated_cost_usd'], 0.0000001);
        $this->assertTrue($usage['has_unpriced_usage']);
        $this->assertSame(201, collect($usage['by_feature'])->firstWhere('key', 'summary')['calls']);
        $this->assertSame(4, collect($usage['by_feature'])->firstWhere('key', 'intent')['calls']);
        $this->assertSame(201, collect($usage['by_model'])->firstWhere('model', 'model-a')['calls']);
        $this->assertSame(4, collect($usage['by_model'])->firstWhere('model', 'model-b')['calls']);
    }

    private function messagingTenant(string $name): array
    {
        [$organization] = $this->tenant($name);
        $department = Department::query()->create(['organization_id' => $organization->id, 'name' => $name, 'slug' => Str::slug($name), 'is_active' => true]);
        $instance = $this->channelInstance($organization, Str::slug($name), true, 'connected');
        $conversation = DB::table('conversations')->insertGetId([
            'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id, 'status' => 'open', 'priority' => 'normal',
            'origin' => 'whatsapp', 'unread_count' => 0, 'requires_human' => true, 'bot_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$organization, $conversation, $instance->id];
    }

    private function message(int $organizationId, int $conversationId, int $instanceId, string $direction, Carbon $createdAt, ?Carbon $sentAt, ?Carbon $receivedAt): void
    {
        DB::table('conversation_messages')->insert([
            'organization_id' => $organizationId, 'conversation_id' => $conversationId, 'whatsapp_instance_id' => $instanceId,
            'direction' => $direction, 'sender_type' => $direction === 'inbound' ? 'contact' : 'attendant',
            'message_type' => 'text', 'status' => 'sent', 'sent_at' => $sentAt, 'received_at' => $receivedAt,
            'ai_processed' => false, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function channelInstance(Organization $organization, string $key, bool $active, string $status): WhatsappInstance
    {
        return WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => $key, 'provider' => 'evolution_go',
            'instance_key' => $key.'-'.$organization->id, 'base_url' => 'https://example.test', 'api_key' => 'secret',
            'status' => $status, 'is_active' => $active,
        ]);
    }

    private function tenant(string $name): array
    {
        $organization = Organization::query()->create(['name' => $name, 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);

        return [$organization, $admin];
    }

    private function usageRow(int $organizationId, string $feature, string $model, int $input, int $output, int $total, float $cost, Carbon $createdAt): array
    {
        return [
            'organization_id' => $organizationId, 'provider' => 'openai', 'feature' => $feature, 'model' => $model,
            'input_tokens' => $input, 'output_tokens' => $output, 'total_tokens' => $total,
            'estimated_cost_usd' => $cost, 'currency' => 'USD', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ];
    }
}
