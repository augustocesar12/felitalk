<?php

namespace Tests\Feature;

use App\Contracts\AI\AIProvider;
use App\Data\AI\AIRequest;
use App\Data\AI\AIResult;
use App\Exceptions\AIFeatureUnavailable;
use App\Models\ApiUsageLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Services\AI\AIProviderRegistry;
use App\Services\AI\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AIAssistantGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.enabled' => false]);
    }

    public function test_gateway_supports_all_assistive_features_and_never_performs_business_actions(): void
    {
        [$conversation, $user] = $this->fixture();
        $this->fakeProvider([
            ['summary' => 'Cliente quer conhecer a proposta.'],
            ['intent' => 'sales', 'confidence' => .91],
            ['topic' => 'orçamento', 'confidence' => .86],
            ['reply' => 'Posso preparar uma proposta. Qual volume você precisa?'],
            ['likely' => true, 'title' => 'Proposta de produção', 'confidence' => .88],
        ]);
        $service = app(AIService::class);
        $this->assertSame('Cliente quer conhecer a proposta.', $service->summarizeConversation($conversation, $user)['summary']);
        $this->assertSame('sales', $service->classifyIntent($conversation, $user)['intent']);
        $this->assertSame('orçamento', $service->detectTopic($conversation, $user)['topic']);
        $this->assertStringContainsString('proposta', $service->suggestReply($conversation, $user)['reply']);
        $this->assertTrue($service->detectOpportunity($conversation, $user)['likely']);
        $this->assertDatabaseCount('api_usage_logs', 5);
        $this->assertDatabaseHas('conversation_topics', ['conversation_id' => $conversation->id, 'source' => 'ai']);
        $this->assertDatabaseCount('crm_opportunities', 0);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertTrue($conversation->fresh()->metadata['ai_reply_suggestion']['human_confirmation_required']);
    }

    public function test_gateway_minimizes_personal_data_and_records_usage_cost_latency_and_status(): void
    {
        [$conversation, $user] = $this->fixture('Meu email é pessoa@example.com e telefone +55 11 99999-9999');
        $provider = $this->fakeProvider([['intent' => 'support', 'confidence' => .8]]);
        app(AIService::class)->classifyIntent($conversation, $user);
        $this->assertStringContainsString('[email omitido]', $provider->requests[0]->input);
        $this->assertStringContainsString('[telefone omitido]', $provider->requests[0]->input);
        $log = ApiUsageLog::query()->sole();
        $this->assertSame('success', $log->metadata['status']);
        $this->assertGreaterThan(0, $log->metadata['latency_ms']);
        $this->assertSame('0.000003', $log->estimated_cost_usd);
    }

    public function test_invalid_schema_and_provider_failure_are_non_blocking_and_audited(): void
    {
        [$conversation, $user] = $this->fixture();
        $this->fakeProvider([['intent' => 'sales']]);
        $this->actingAs($user)->postJson(route('conversations.ai', [$conversation, 'intent']))
            ->assertStatus(502)->assertJsonPath('code', 'ai_unavailable');
        $this->assertSame('open', $conversation->fresh()->status);
        $this->assertDatabaseHas('api_usage_logs', ['feature' => 'ai_intent']);
        $this->assertSame('failed', ApiUsageLog::query()->sole()->metadata['status']);
    }

    public function test_budget_and_feature_policy_are_tenant_scoped(): void
    {
        [$conversation, $user, $organization] = $this->fixture();
        $organization->update(['settings' => ['ai_budget' => ['daily_usd' => 0.01]]]);
        ApiUsageLog::query()->create(['organization_id' => $organization->id, 'feature' => 'ai_summary', 'provider' => 'fake', 'estimated_cost_usd' => .01]);
        $this->fakeProvider([['summary' => 'não deve executar']]);
        $this->expectException(AIFeatureUnavailable::class);
        app(AIService::class)->summarizeConversation($conversation, $user);
    }

    public function test_controller_denies_cross_tenant_conversation(): void
    {
        [$conversation] = $this->fixture();
        [, $otherUser] = $this->fixture();
        $this->fakeProvider([['summary' => 'x']]);
        $this->actingAs($otherUser)->postJson(route('conversations.ai', [$conversation, 'summary']))->assertForbidden();
    }

    public function test_copilot_panel_is_hidden_until_its_ui_release_flag_is_enabled(): void
    {
        [$conversation, $user] = $this->fixture();

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertDontSee('Copiloto IA');

        config(['features.ui.ai_copilot' => true]);

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Copiloto IA');
    }

    private function fakeProvider(array $outputs): object
    {
        $provider = new class($outputs) implements AIProvider
        {
            public array $requests = [];

            public function __construct(private array $outputs) {}

            public function key(): string
            {
                return 'openai';
            }

            public function generate(AIRequest $request): AIResult
            {
                $this->requests[] = $request;
                $output = array_shift($this->outputs);
                if ($output instanceof \Throwable) {
                    throw $output;
                }

                return new AIResult($output, 'fake', 'gpt-5-nano', 10, 5, 'fake-'.count($this->requests));
            }
        };
        $this->app->instance(AIProviderRegistry::class, new AIProviderRegistry([$provider]));

        return $provider;
    }

    private function fixture(string $body = 'Quero um orçamento para 2.000 unidades.'): array
    {
        $organization = Organization::query()->create(['name' => 'Tenant '.uniqid(), 'plan' => Organization::PLAN_PRO, 'is_active' => true]);
        $department = Department::query()->create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento-'.uniqid(), 'is_default' => true, 'is_active' => true]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'email_verified_at' => now()]);
        $contact = Contact::query()->create(['organization_id' => $organization->id, 'name' => 'Cliente', 'phone' => '5511999999999', 'is_active' => true]);
        $conversation = Conversation::query()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id, 'current_department_id' => $department->id, 'origin' => 'whatsapp', 'status' => 'open', 'opened_at' => now()]);
        ConversationMessage::query()->create(['organization_id' => $organization->id, 'conversation_id' => $conversation->id, 'sender_type' => 'contact', 'direction' => 'inbound', 'body' => $body, 'message_type' => 'text', 'status' => 'received']);

        return [$conversation, $user, $organization];
    }
}
