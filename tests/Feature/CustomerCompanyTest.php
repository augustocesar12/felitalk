<?php

namespace Tests\Feature;

use App\Models\AuditTrail;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\CustomerCompany;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationStorageUsage;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Customers\ConversationCompanyResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_form_looks_up_cnpj_and_returns_safe_prefill_data(): void
    {
        [, , $admin] = $this->tenant('Tenant A');
        Http::fake([
            'https://brasilapi.com.br/api/cnpj/v1/11444777000161' => Http::response([
                'razao_social' => 'XPTO CONTABILIDADE LTDA',
                'nome_fantasia' => 'XPTO',
                'email' => 'CONTATO@XPTO.TEST',
                'ddd_telefone_1' => '1133334444',
                'descricao_situacao_cadastral' => 'ATIVA',
                'qsa' => [['cnpj_cpf_do_socio' => '00000000000']],
            ]),
        ]);

        $this->actingAs($admin)
            ->getJson(route('customer-companies.lookup-cnpj', ['cnpj' => '11.444.777/0001-61']))
            ->assertOk()
            ->assertExactJson(['data' => [
                'legal_name' => 'XPTO CONTABILIDADE LTDA',
                'trade_name' => 'XPTO',
                'email' => 'CONTATO@XPTO.TEST',
                'phone' => '(11) 3333-4444',
                'registration_status' => 'ATIVA',
            ]]);

        Http::assertSentCount(1);
        $this->actingAs($admin)->get(route('customer-companies.create'))
            ->assertOk()
            ->assertSee(route('customer-companies.lookup-cnpj'), false)
            ->assertSee('dados serão consultados ao sair deste campo');
    }

    public function test_cnpj_lookup_validates_access_input_and_provider_failures(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $viewer = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_VIEWER,
            'is_active' => true,
        ]);
        $department->users()->attach($viewer->id, [
            'organization_id' => $organization->id,
            'role' => 'viewer',
            'is_active' => true,
        ]);

        $this->actingAs($viewer)
            ->getJson(route('customer-companies.lookup-cnpj', ['cnpj' => '11.444.777/0001-61']))
            ->assertForbidden();
        $this->actingAs($admin)
            ->getJson(route('customer-companies.lookup-cnpj', ['cnpj' => '12.345.678/0001-90']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Informe um CNPJ válido, incluindo os dígitos verificadores.');

        Cache::forget('customer-company:cnpj:11444777000161');
        Http::fake(['*' => Http::sequence()->push([], 404)->push([], 503)]);
        $this->actingAs($admin)
            ->getJson(route('customer-companies.lookup-cnpj', ['cnpj' => '11.444.777/0001-61']))
            ->assertNotFound()
            ->assertJsonPath('message', 'CNPJ não encontrado na base consultada. Confira o número informado.');

        $this->actingAs($admin)
            ->getJson(route('customer-companies.lookup-cnpj', ['cnpj' => '19.131.243/0001-97']))
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'A consulta de CNPJ está indisponível no momento. Você pode preencher os dados manualmente.');
    }

    public function test_attendant_creates_draft_and_manages_contact_links_without_editing_master_data(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $department->users()->attach($attendant->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $contact = $this->contact($organization, 'João', '5511990000099');

        $this->actingAs($attendant)->get(route('customer-companies.create'))
            ->assertOk()
            ->assertSee('Cadastro em rascunho')
            ->assertSee('aguardando validação');
        $this->actingAs($attendant)->post(route('customer-companies.store'), [
            'legal_name' => 'Empresa informada pelo atendimento',
            'status' => CustomerCompany::STATUS_ACTIVE,
            'department_id' => $department->id,
            'responsible_user_id' => $attendant->id,
        ])->assertRedirect();

        $company = CustomerCompany::query()->where('legal_name', 'Empresa informada pelo atendimento')->firstOrFail();
        $this->assertSame(CustomerCompany::STATUS_DRAFT, $company->status);
        $this->assertNull($company->responsible_user_id);
        $this->actingAs($attendant)->put(route('customer-companies.update', $company), [
            'legal_name' => 'Alteração indevida',
            'status' => CustomerCompany::STATUS_ACTIVE,
            'department_id' => $department->id,
        ])->assertForbidden();

        $this->actingAs($attendant)->post(route('customer-companies.contacts.store', $company), [
            'contact_id' => $contact->id,
            'role' => 'Representante',
            'is_primary' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('customer_company_contact', [
            'customer_company_id' => $company->id,
            'contact_id' => $contact->id,
            'role' => 'Representante',
            'is_primary' => true,
        ]);
    }

    public function test_department_responsible_validates_and_manages_company_in_own_department(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        $responsible = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_RESPONSIBLE,
            'is_active' => true,
        ]);
        $department->users()->attach($responsible->id, [
            'organization_id' => $organization->id,
            'role' => 'responsible',
            'is_active' => true,
        ]);
        $company = CustomerCompany::query()->create([
            'organization_id' => $organization->id,
            'legal_name' => 'Empresa para validação',
            'status' => CustomerCompany::STATUS_DRAFT,
            'department_id' => $department->id,
        ]);

        $this->actingAs($responsible)->get(route('customer-companies.edit', $company))->assertOk();
        $this->actingAs($responsible)->patch(route('customer-companies.toggle-status', $company))->assertRedirect();
        $this->assertSame(CustomerCompany::STATUS_ACTIVE, $company->fresh()->status);
        $this->assertDatabaseHas('audit_trails', [
            'action' => 'customer_company.status_changed',
            'entity_id' => $company->id,
            'actor_id' => $responsible->id,
        ]);
    }

    public function test_attendant_cannot_link_contact_to_company_outside_visible_departments(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        $otherDepartment = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Financeiro',
            'slug' => 'financeiro-'.$organization->id,
            'is_active' => true,
        ]);
        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $department->users()->attach($attendant->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $company = CustomerCompany::query()->create([
            'organization_id' => $organization->id,
            'legal_name' => 'Empresa Financeira',
            'status' => CustomerCompany::STATUS_ACTIVE,
            'department_id' => $otherDepartment->id,
        ]);
        $contact = $this->contact($organization, 'Contato', '5511990000098');

        $this->actingAs($attendant)->post(route('customer-companies.contacts.store', $company), [
            'contact_id' => $contact->id,
        ])->assertForbidden();
        $this->assertDatabaseMissing('customer_company_contact', [
            'customer_company_id' => $company->id,
            'contact_id' => $contact->id,
        ]);
    }

    public function test_admin_creates_edits_searches_and_normalizes_company(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');

        $this->actingAs($admin)->post(route('customer-companies.store'), [
            'legal_name' => 'CNPJ ausente', 'tax_id_type' => 'cnpj',
            'status' => 'active', 'department_id' => $department->id,
        ])->assertSessionHasErrors('tax_id');
        $this->actingAs($admin)->post(route('customer-companies.store'), [
            'legal_name' => 'XPTO Contabilidade Ltda.', 'trade_name' => 'XPTO',
            'tax_id_type' => 'cnpj', 'tax_id' => '11.444.777/0001-61', 'status' => 'active',
            'department_id' => $department->id, 'responsible_user_id' => $admin->id,
        ])->assertRedirect();

        $company = CustomerCompany::query()->firstOrFail();
        $this->assertSame('11444777000161', $company->tax_id_normalized);
        $this->assertSame('cnpj', $company->tax_id_type);
        $this->actingAs($admin)->get(route('customer-companies.index', ['search' => 'XPTO']))
            ->assertOk()->assertSee('XPTO Contabilidade Ltda.')->assertSee('Abrir visão 360');
        $this->actingAs($admin)->put(route('customer-companies.update', $company), [
            'legal_name' => 'XPTO Contabilidade S.A.', 'trade_name' => 'XPTO',
            'tax_id_type' => 'cnpj', 'tax_id' => '11.444.777/0001-61', 'status' => 'inactive',
            'department_id' => $department->id, 'responsible_user_id' => $admin->id,
        ])->assertRedirect(route('customer-companies.show', $company));
        $this->assertSame('inactive', $company->fresh()->status);
        $this->assertDatabaseHas('audit_trails', ['action' => 'customer_company.updated', 'entity_id' => $company->id]);
    }

    public function test_brazilian_company_requires_a_valid_cnpj_but_foreign_document_remains_flexible(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');

        $this->actingAs($admin)->post(route('customer-companies.store'), [
            'legal_name' => 'Documento inválido', 'tax_id_type' => 'cnpj',
            'tax_id' => '12.345.678/0001-90', 'status' => 'active', 'department_id' => $department->id,
        ])->assertSessionHasErrors('tax_id');
        $this->assertDatabaseMissing('customer_companies', ['legal_name' => 'Documento inválido']);

        $this->actingAs($admin)->post(route('customer-companies.store'), [
            'legal_name' => 'Foreign LLC', 'tax_id_type' => 'foreign',
            'tax_id' => 'US-98-7654321', 'status' => 'active', 'department_id' => $department->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('customer_companies', [
            'organization_id' => $organization->id, 'legal_name' => 'Foreign LLC',
            'tax_id_normalized' => 'US987654321',
        ]);
    }

    public function test_tax_id_is_unique_only_inside_tenant(): void
    {
        [$first] = $this->tenant('Tenant A');
        [$second] = $this->tenant('Tenant B');
        CustomerCompany::query()->create(['organization_id' => $first->id, 'legal_name' => 'A', 'tax_id_type' => 'cnpj', 'tax_id' => '1', 'tax_id_normalized' => '1']);
        CustomerCompany::query()->create(['organization_id' => $second->id, 'legal_name' => 'B', 'tax_id_type' => 'cnpj', 'tax_id' => '1', 'tax_id_normalized' => '1']);

        $this->assertSame(2, CustomerCompany::query()->count());
    }

    public function test_tenant_and_department_visibility_are_enforced(): void
    {
        [$first, $firstDepartment, $admin] = $this->tenant('Tenant A');
        [$second, $secondDepartment] = $this->tenant('Tenant B');
        $company = CustomerCompany::query()->create(['organization_id' => $second->id, 'legal_name' => 'Empresa B', 'department_id' => $secondDepartment->id]);
        $this->actingAs($admin)->get(route('customer-companies.show', $company))->assertForbidden();

        $restricted = User::factory()->create(['organization_id' => $first->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $companyA = CustomerCompany::query()->create(['organization_id' => $first->id, 'legal_name' => 'Empresa A', 'department_id' => $firstDepartment->id]);
        $this->actingAs($restricted)->get(route('customer-companies.show', $companyA))->assertForbidden();
        $firstDepartment->users()->attach($restricted->id, ['organization_id' => $first->id, 'role' => 'attendant', 'is_active' => true]);
        $this->actingAs($restricted)->get(route('customer-companies.show', $companyA))->assertOk();
    }

    public function test_contact_has_many_companies_primary_and_unlink_does_not_delete_contact(): void
    {
        [$organization, , $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000001');
        $first = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO']);
        $second = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'ABC']);

        foreach ([$first, $second] as $company) {
            $this->actingAs($admin)->post(route('customer-companies.contacts.store', $company), [
                'contact_id' => $contact->id, 'role' => 'Sócio', 'position' => 'Diretor', 'is_primary' => true,
            ])->assertRedirect();
        }
        $this->assertCount(2, $contact->fresh()->customerCompanies);
        $this->assertTrue((bool) $first->fresh()->contacts->first()->pivot->is_primary);

        $this->actingAs($admin)->patch(route('customer-companies.contacts.update', [$first, $contact]), [
            'role' => 'Responsável financeiro', 'position' => 'Gerente', 'is_primary' => false,
        ])->assertRedirect();
        $updatedRelation = $first->fresh()->contacts->first()->pivot;
        $this->assertSame('Responsável financeiro', $updatedRelation->role);
        $this->assertSame('Gerente', $updatedRelation->position);
        $this->assertFalse((bool) $updatedRelation->is_primary);

        $this->actingAs($admin)->delete(route('customer-companies.contacts.destroy', [$first, $contact]))->assertRedirect();
        $this->assertDatabaseHas('contacts', ['id' => $contact->id]);
        $this->assertDatabaseMissing('customer_company_contact', ['customer_company_id' => $first->id, 'contact_id' => $contact->id]);
    }

    public function test_cross_tenant_contact_link_is_rejected(): void
    {
        [$first, , $admin] = $this->tenant('Tenant A');
        [$second] = $this->tenant('Tenant B');
        $company = CustomerCompany::query()->create(['organization_id' => $first->id, 'legal_name' => 'XPTO']);
        $foreignContact = $this->contact($second, 'Outro', '5511990000002');

        $this->actingAs($admin)->post(route('customer-companies.contacts.store', $company), ['contact_id' => $foreignContact->id])
            ->assertSessionHasErrors('contact_id');
        $this->assertDatabaseCount('customer_company_contact', 0);
    }

    public function test_restricted_manager_can_only_create_company_in_managed_department(): void
    {
        [$organization, $managed] = $this->tenant('Tenant A');
        $other = Department::query()->create(['organization_id' => $organization->id, 'name' => 'Outro', 'slug' => 'outro', 'is_active' => true]);
        $manager = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $managed->users()->attach($manager->id, ['organization_id' => $organization->id, 'role' => 'manager', 'is_active' => true]);

        $this->actingAs($manager)->post(route('customer-companies.store'), [
            'legal_name' => 'Fora do escopo', 'status' => 'active', 'department_id' => $other->id,
        ])->assertSessionHasErrors('department_id');
        $this->actingAs($manager)->post(route('customer-companies.store'), [
            'legal_name' => 'Dentro do escopo', 'status' => 'active', 'department_id' => $managed->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('customer_companies', ['legal_name' => 'Dentro do escopo', 'department_id' => $managed->id]);
    }

    public function test_resolver_handles_zero_one_and_multiple_companies_without_arbitrary_choice(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000003');
        $conversation = $this->conversation($organization, $department, $contact);
        $resolver = app(ConversationCompanyResolver::class);

        $this->assertNull($resolver->resolve($conversation));
        $first = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO', 'status' => 'active']);
        $first->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $this->assertSame($first->id, $resolver->resolve($conversation->fresh())->id);
        $this->assertSame('single_company_relation', $conversation->fresh()->metadata['company_resolution']['source']);

        $otherConversation = $this->conversation($organization, $department, $contact);
        $second = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'ABC', 'status' => 'active']);
        $second->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $this->assertNull($resolver->resolve($otherConversation));
        $this->assertNull($otherConversation->fresh()->customer_company_id);
    }

    public function test_explicit_tax_id_resolves_only_related_company_in_same_tenant_idempotently(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        [$foreign] = $this->tenant('Tenant B');
        $contact = $this->contact($organization, 'João', '5511990000004');
        $conversation = $this->conversation($organization, $department, $contact);
        $xpto = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO', 'status' => 'active', 'tax_id_type' => 'cnpj', 'tax_id' => '12.345.678/0001-90', 'tax_id_normalized' => '12345678000190']);
        $abc = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'ABC', 'status' => 'active']);
        $foreignCompany = CustomerCompany::query()->create(['organization_id' => $foreign->id, 'legal_name' => 'Foreign', 'status' => 'active', 'tax_id_type' => 'cnpj', 'tax_id_normalized' => '99999999000199']);
        $xpto->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $abc->contacts()->attach($contact->id, ['organization_id' => $organization->id]);

        $resolver = app(ConversationCompanyResolver::class);
        $this->assertSame($xpto->id, $resolver->resolve($conversation, 'Preciso do imposto da empresa 12.345.678/0001-90')->id);
        $resolver->resolve($conversation->fresh(), '12.345.678/0001-90 novamente');
        $this->assertSame(1, AuditTrail::query()->where('action', 'conversation.company_context_changed')->count());
        $other = $this->conversation($organization, $department, $contact);
        $this->assertNull($resolver->resolve($other, 'CNPJ 99.999.999/0001-99'));
        $this->assertNotSame($foreignCompany->id, $other->fresh()->customer_company_id);
    }

    public function test_manual_context_change_validates_relation_and_is_audited(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000005');
        $conversation = $this->conversation($organization, $department, $contact);
        $linked = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO']);
        $unlinked = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'ABC']);
        $linked->contacts()->attach($contact->id, ['organization_id' => $organization->id, 'role' => 'Sócio']);

        $this->actingAs($admin)->patch(route('conversations.customer-company.update', $conversation), ['customer_company_id' => $unlinked->id])
            ->assertSessionHasErrors('customer_company_id');
        $this->actingAs($admin)->patch(route('conversations.customer-company.update', $conversation), ['customer_company_id' => $linked->id])
            ->assertRedirect();
        $this->assertSame($linked->id, $conversation->fresh()->customer_company_id);
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $conversation->id, 'event_type' => 'conversation.company_context_changed']);
        $this->actingAs($admin)->patch(route('conversations.customer-company.update', $conversation), ['customer_company_id' => null])->assertRedirect();
        $auditCount = AuditTrail::query()->where('action', 'conversation.company_context_changed')->count();
        $this->actingAs($admin)->patch(route('conversations.customer-company.update', $conversation), ['customer_company_id' => null])->assertRedirect();
        $this->assertSame($auditCount, AuditTrail::query()->where('action', 'conversation.company_context_changed')->count());
    }

    public function test_outbound_start_rejects_unlinked_company_before_creating_conversation(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000008');
        $company = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'Sem vínculo']);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'instance-'.$organization->id, 'base_url' => 'https://evolution.test',
            'api_key' => 'test-key', 'status' => 'connected', 'is_active' => true,
        ]);

        $this->actingAs($admin)->post(route('conversations.start'), [
            'whatsapp_instance_id' => $instance->id, 'department_id' => $department->id,
            'contact_id' => $contact->id, 'customer_company_id' => $company->id, 'body' => 'Olá',
        ])->assertSessionHasErrors('customer_company_id');
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_attendant_only_sees_and_selects_company_context_from_visible_departments(): void
    {
        [$organization, $department] = $this->tenant('Tenant A');
        $otherDepartment = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Restrito',
            'slug' => 'restrito-'.$organization->id,
            'is_active' => true,
        ]);
        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $department->users()->attach($attendant->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $contact = $this->contact($organization, 'João', '5511990000018');
        $visibleCompany = CustomerCompany::query()->create([
            'organization_id' => $organization->id,
            'legal_name' => 'Empresa visível',
            'department_id' => $department->id,
        ]);
        $hiddenCompany = CustomerCompany::query()->create([
            'organization_id' => $organization->id,
            'legal_name' => 'Empresa restrita',
            'department_id' => $otherDepartment->id,
        ]);
        $visibleCompany->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $hiddenCompany->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'instance-'.$organization->id,
            'base_url' => 'https://evolution.test',
            'api_key' => 'test-key',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $response = $this->actingAs($attendant)
            ->get(route('conversations.index'))
            ->assertOk()
            ->assertSee('Empresa representada neste atendimento');
        $this->assertStringContainsString(json_encode('Empresa visível'), $response->getContent());
        $this->assertStringNotContainsString(json_encode('Empresa restrita'), $response->getContent());

        $this->actingAs($attendant)->post(route('conversations.start'), [
            'whatsapp_instance_id' => $instance->id,
            'department_id' => $department->id,
            'contact_id' => $contact->id,
            'customer_company_id' => $hiddenCompany->id,
            'body' => 'Olá',
        ])->assertForbidden();
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_conversation_links_existing_company_to_contact_and_uses_it_as_context(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        [$foreignOrganization] = $this->tenant('Tenant B');
        $contact = $this->contact($organization, 'João', '5511990000010');
        $conversation = $this->conversation($organization, $department, $contact);
        $company = CustomerCompany::query()->create([
            'organization_id' => $organization->id, 'legal_name' => 'XPTO',
            'department_id' => $department->id,
        ]);
        $foreignCompany = CustomerCompany::query()->create([
            'organization_id' => $foreignOrganization->id, 'legal_name' => 'Empresa de outro tenant',
        ]);

        $this->actingAs($admin)->post(route('conversations.customer-company.link', $conversation), [
            'customer_company_id' => $foreignCompany->id,
        ])->assertSessionHasErrors('customer_company_id');
        $this->assertDatabaseMissing('customer_company_contact', ['customer_company_id' => $foreignCompany->id, 'contact_id' => $contact->id]);

        $this->actingAs($admin)->post(route('conversations.customer-company.link', $conversation), [
            'customer_company_id' => $company->id,
            'role' => 'Sócio',
            'position' => 'Diretor',
            'is_primary' => true,
        ])->assertRedirect();

        $relation = $company->fresh()->contacts->first()->pivot;
        $this->assertSame($contact->id, $company->fresh()->contacts->first()->id);
        $this->assertSame('Sócio', $relation->role);
        $this->assertTrue((bool) $relation->is_primary);
        $this->assertSame($company->id, $conversation->fresh()->customer_company_id);
        $this->assertDatabaseHas('audit_trails', ['action' => 'customer_company.contact_linked', 'entity_id' => $company->id]);
    }

    public function test_company_created_from_conversation_links_contact_and_returns_to_attendance(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000011');
        $conversation = $this->conversation($organization, $department, $contact);

        $this->actingAs($admin)->get(route('customer-companies.create', ['link_conversation_id' => $conversation->id]))
            ->assertOk()->assertSee('João')->assertSee('Cadastro iniciado pelo atendimento');
        $this->actingAs($admin)->post(route('customer-companies.store'), [
            'link_conversation_id' => $conversation->id,
            'legal_name' => 'Nova Empresa Ltda.',
            'tax_id_type' => 'cnpj',
            'tax_id' => '11.444.777/0001-61',
            'status' => 'active',
            'department_id' => $department->id,
            'contact_role' => 'Responsável administrativo',
            'contact_is_primary' => true,
        ])->assertRedirect(route('conversations.show', $conversation));

        $company = CustomerCompany::query()->where('legal_name', 'Nova Empresa Ltda.')->firstOrFail();
        $this->assertSame($company->id, $conversation->fresh()->customer_company_id);
        $this->assertDatabaseHas('customer_company_contact', [
            'customer_company_id' => $company->id,
            'contact_id' => $contact->id,
            'role' => 'Responsável administrativo',
            'is_primary' => true,
        ]);
    }

    public function test_identified_company_and_contact_role_are_rendered_in_conversation_sidebar(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000009');
        $company = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO Contabilidade Ltda.', 'trade_name' => 'XPTO']);
        $company->contacts()->attach($contact->id, ['organization_id' => $organization->id, 'role' => 'Sócio']);
        $conversation = $this->conversation($organization, $department, $contact, $company);

        $this->actingAs($admin)->get(route('conversations.show', $conversation))
            ->assertOk()->assertSee('XPTO')->assertSee('Sócio')->assertSee('Alterar contexto');
    }

    public function test_company_360_aggregates_documents_without_copying_storage_or_quota(): void
    {
        Storage::fake('local');
        Storage::fake('r2');
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'João', '5511990000006');
        $company = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'XPTO']);
        $company->contacts()->attach($contact->id, ['organization_id' => $organization->id]);
        $conversation = $this->conversation($organization, $department, $contact, $company);
        $message = ConversationMessage::query()->create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'department_id' => $department->id, 'direction' => 'inbound', 'sender_type' => 'contact',
            'message_type' => 'document', 'status' => 'received', 'contact_phone' => $contact->phone,
        ]);
        Storage::disk('local')->put('attachments/company/file.pdf', 'content');
        ConversationAttachment::query()->create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $department->id, 'direction' => 'inbound', 'media_type' => 'document',
            'mime_type' => 'application/pdf', 'file_size' => 7, 'storage_disk' => 'local',
            'storage_path' => 'attachments/company/file.pdf', 'stored_name' => 'file.pdf',
            'display_name' => 'Contrato.pdf', 'original_name' => 'Contrato.pdf',
        ]);
        ConversationAttachment::query()->create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id, 'department_id' => $department->id,
            'direction' => 'outbound', 'media_type' => 'document', 'mime_type' => 'application/pdf',
            'file_size' => 3, 'storage_disk' => 'r2', 'storage_path' => 'organizations/test/attachments/file-r2.pdf',
            'stored_name' => 'file-r2.pdf', 'display_name' => 'Comprovante.pdf', 'original_name' => 'Comprovante.pdf',
        ]);
        OrganizationStorageUsage::query()->create(['organization_id' => $organization->id, 'storage_uuid' => fake()->uuid(), 'used_bytes' => 10, 'reserved_bytes' => 0]);

        $this->actingAs($admin)->get(route('customer-companies.show', $company))
            ->assertOk()->assertSee('Contrato.pdf')->assertSee('Comprovante.pdf')->assertSee('João')->assertSee('Documentos');
        $this->assertSame(2, ConversationAttachment::query()->count());
        $this->assertSame(10, OrganizationStorageUsage::query()->value('used_bytes'));
        Storage::disk('local')->assertExists('attachments/company/file.pdf');
    }

    public function test_old_conversation_without_company_and_sidebar_remain_available(): void
    {
        [$organization, $department, $admin] = $this->tenant('Tenant A');
        $contact = $this->contact($organization, 'Sem empresa', '5511990000007');
        $conversation = $this->conversation($organization, $department, $contact);

        $this->actingAs($admin)->get(route('conversations.show', $conversation))
            ->assertOk()->assertSee('Sem empresa')->assertSee('Contato sem empresa vinculada')->assertSee('Cadastrar nova empresa');
        $this->assertNull($conversation->customer_company_id);
    }

    private function tenant(string $name): array
    {
        $organization = Organization::query()->create(['name' => $name, 'timezone' => 'America/Sao_Paulo', 'is_active' => true]);
        $department = Department::query()->create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento-'.$organization->id, 'is_default' => true, 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);

        return [$organization, $department, $admin];
    }

    private function contact(Organization $organization, string $name, string $phone): Contact
    {
        return Contact::query()->create(['organization_id' => $organization->id, 'name' => $name, 'phone' => $phone, 'contact_type' => 'unknown', 'is_active' => true]);
    }

    private function conversation(Organization $organization, Department $department, Contact $contact, ?CustomerCompany $company = null): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $organization->id, 'contact_id' => $contact->id,
            'customer_company_id' => $company?->id, 'current_department_id' => $department->id,
            'status' => 'open', 'priority' => 'normal', 'origin' => 'whatsapp', 'last_message_at' => now(),
        ]);
    }
}
