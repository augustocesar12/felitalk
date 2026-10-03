<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\ApiUsageLog;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardUsageSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_preserves_operational_cards_and_adds_tenant_isolated_usage_summary(): void
    {
        Carbon::setTestNow('2026-10-03 12:00:00');
        [$organization, $admin, $conversation, $instance] = $this->operationalTenant('Dashboard');
        [$other, , $otherConversation, $otherInstance] = $this->operationalTenant('Other');
        $this->bindQuota(100);
        app(StorageQuotaService::class)->reconcile($organization->id, 20);

        // The existing today metric intentionally keeps created_at semantics.
        $this->message($organization->id, $conversation, $instance, 'inbound', now(), null, now()->subDays(8));
        $this->message($organization->id, $conversation, $instance, 'outbound', now(), now(), null);
        // The reusable 7-day summary uses the provider timestamp, even for a legacy-created row.
        $this->message($organization->id, $conversation, $instance, 'inbound', now()->subDays(20), null, now());
        $this->message($other->id, $otherConversation, $otherInstance, 'inbound', now(), null, now());

        ApiUsageLog::query()->create([
            'organization_id' => $organization->id, 'provider' => 'openai', 'feature' => 'ai_summary',
            'model' => 'test-model', 'input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15,
            'estimated_cost_usd' => 0.25, 'currency' => 'USD',
        ]);
        $oldUsage = ApiUsageLog::query()->create([
            'organization_id' => $organization->id, 'provider' => 'openai', 'feature' => 'ai_intent',
            'model' => 'test-model', 'total_tokens' => 20, 'estimated_cost_usd' => 2, 'currency' => 'USD',
        ]);
        $oldUsage->forceFill(['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)])->saveQuietly();
        ApiUsageLog::query()->create([
            'organization_id' => $other->id, 'provider' => 'openai', 'feature' => 'ai_summary',
            'model' => 'test-model', 'total_tokens' => 100, 'estimated_cost_usd' => 4, 'currency' => 'USD',
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Fila de atendimento')
            ->assertSee('Movimento da operação')
            ->assertSee('Canais do WhatsApp')
            ->assertSee('Atendimentos recentes')
            ->assertSee('Consumo local')
            ->assertViewHas('messagesToday', fn (object $today) => (int) $today->total === 2 && (int) $today->inbound === 1 && (int) $today->outbound === 1)
            ->assertViewHas('sevenDayMessages', fn (array $messages) => $messages['received'] === 1 && $messages['sent'] === 1 && count($messages['points']) === 7)
            ->assertViewHas('monthlyAiUsage', fn (array $usage) => $usage['calls'] === 1 && $usage['total_tokens'] === 15 && abs($usage['estimated_cost_usd'] - 0.25) < 0.000001)
            ->assertViewHas('storageUsage', fn (array $storage) => $storage['percent'] === 20 && $storage['status'] === 'normal')
            ->assertSee('US$ 0,250000')
            ->assertSee('Estimativa baseada no uso registrado pelo FeliTalk.', false)
            ->assertSee('href="'.route('customer-area.index', ['period' => '7d']).'"', false)
            ->assertSee('href="'.route('customer-area.index', ['period' => 'current_month']).'"', false)
            ->assertDontSee('Custos Meta')
            ->assertDontSee('Classificação das mensagens')
            ->assertDontSee('8 / 10');
    }

    public function test_dashboard_shows_compact_empty_ai_state_and_storage_attention(): void
    {
        [$organization, $admin] = $this->tenant('Warning');
        $this->grant($organization);
        $this->bindQuota(100);
        app(StorageQuotaService::class)->reconcile($organization->id, 85);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nenhum consumo de IA no mês.')
            ->assertDontSee('US$ 0,000000')
            ->assertSee('85%')
            ->assertSee('Atenção: utilização acima de 80%.')
            ->assertSee('ft-dashboard-usage-card is-warning', false);
    }

    private function operationalTenant(string $name): array
    {
        [$organization, $admin] = $this->tenant($name);
        $this->grant($organization);
        $department = Department::query()->create([
            'organization_id' => $organization->id, 'name' => $name, 'slug' => Str::slug($name), 'is_active' => true,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => $name, 'provider' => 'evolution_go',
            'instance_key' => Str::slug($name).'-'.$organization->id, 'base_url' => 'https://example.test',
            'api_key' => 'secret', 'status' => 'connected', 'is_active' => true,
        ]);
        $conversation = DB::table('conversations')->insertGetId([
            'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id, 'status' => 'open', 'priority' => 'normal',
            'origin' => 'whatsapp', 'unread_count' => 0, 'requires_human' => true, 'bot_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$organization, $admin, $conversation, $instance->id];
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

    private function tenant(string $name): array
    {
        $organization = Organization::query()->create([
            'name' => $name, 'is_active' => true, 'licensing_external_id' => (string) Str::uuid(), 'licensing_status' => 'licensed',
        ]);
        $admin = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);

        return [$organization, $admin];
    }

    private function grant(Organization $organization): void
    {
        OrganizationLicense::query()->create([
            'organization_id' => $organization->id,
            'credentials' => ['client_id' => 'test', 'client_secret' => 'test-secret'],
            'erpro_tenant_id' => $organization->licensing_external_id,
            'snapshot' => [
                'valid' => true, 'status' => 'licensed',
                'entitlements' => ['conversations' => true, 'whatsapp_meta' => false, 'evolution' => true],
                'modules' => ['conversations', 'evolution'],
            ],
            'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour(),
        ]);
        $organization->unsetRelation('license');
    }

    private function bindQuota(int $bytes): void
    {
        app()->bind(StorageQuotaResolver::class, fn () => new class($bytes) implements StorageQuotaResolver
        {
            public function __construct(private readonly int $bytes) {}

            public function quotaBytes(Organization $organization): int
            {
                return $this->bytes;
            }
        });
    }
}
