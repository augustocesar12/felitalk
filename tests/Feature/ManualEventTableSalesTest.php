<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventManualSale;
use App\Models\EventSector;
use App\Models\EventTable;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Events\EventCartService;
use App\Services\Events\EventTableAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ManualEventTableSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_rolls_back_and_reapplies_in_disposable_database(): void
    {
        $migration = require database_path('migrations/2026_11_25_000001_create_manual_event_table_sales.php');
        $this->assertTrue(Schema::hasTable('event_manual_sales'));
        $migration->down();
        $this->assertFalse(Schema::hasTable('event_manual_sales'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('event_manual_sales'));
    }

    private function scenario(bool $permission = true): array
    {
        $organization = Organization::query()->create([
            'name' => 'Organização de teste', 'timezone' => 'America/Sao_Paulo',
            'is_active' => true, 'enabled_addons' => ['events'],
        ]);
        $department = Department::query()->create([
            'organization_id' => $organization->id, 'name' => 'Eventos', 'slug' => 'eventos',
            'is_active' => true, 'event_table_sales_enabled' => true,
        ]);
        $seller = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT]);
        $seller->departments()->attach($department->id, [
            'organization_id' => $organization->id, 'role' => 'attendant', 'is_active' => true,
            'can_manual_sell_event_tables' => $permission,
        ]);
        $event = Event::query()->create([
            'organization_id' => $organization->id, 'name' => 'Jantar', 'starts_at' => now()->addMonth(),
            'sales_start_at' => now()->subHour(), 'sales_end_at' => now()->addWeek(),
            'status' => Event::STATUS_ACTIVE, 'lock_minutes' => 60,
            'allocation_strategy' => 'contiguous_preferred', 'allow_split_tables' => true,
            'available_to_all_enabled_departments' => true,
        ]);
        $sector = EventSector::query()->create([
            'organization_id' => $organization->id, 'event_id' => $event->id,
            'name' => 'Ouro', 'code' => 'O', 'price' => 60000,
            'capacity_per_table' => 6, 'sequence' => 1, 'is_active' => true,
        ]);
        $table = EventTable::query()->create([
            'organization_id' => $organization->id, 'event_id' => $event->id,
            'sector_id' => $sector->id, 'number' => 'O-001', 'sequence' => 1, 'capacity' => 6,
        ]);

        return [$organization, $department, $seller, $event, $table];
    }

    private function saleData(Department $department): array
    {
        return ['department_id' => $department->id, 'buyer_name' => 'Cliente Teste',
            'buyer_phone' => '11999999999', 'payment_method' => 'external_pix',
            'payment_reference' => 'PIX-TESTE-001', 'payment_received' => '1'];
    }

    public function test_authorized_attendant_can_record_received_manual_sale_with_audit_and_no_gateway_call(): void
    {
        [$organization, $department, $seller, $event, $table] = $this->scenario();
        Http::preventStrayRequests();
        $this->actingAs($seller)->get(route('events.sales.show', $event))
            ->assertOk()->assertSee('Registrar venda');
        $data = $this->saleData($department);
        $data['amount'] = 1;
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $data)->assertRedirect(route('events.sales.show', $event));
        $sale = EventManualSale::query()->firstOrFail();
        $this->assertSame($seller->id, $sale->sold_by);
        $this->assertSame(60000, $sale->amount);
        $this->assertSame($sale->id, $table->fresh()->manual_sale_id);
        $this->assertDatabaseHas('event_table_activities', [
            'event_table_id' => $table->id, 'user_id' => $seller->id,
            'action' => 'manual_sale_confirmed', 'manual_sale_id' => $sale->id,
        ]);
        $this->assertDatabaseCount('conversation_messages', 0);
        Http::assertNothingSent();
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('events.show', $event))
            ->assertOk()->assertSee('Venda manual')->assertSee($seller->name);
    }

    public function test_permission_is_explicit_and_read_only_attendant_cannot_enter_sales_page(): void
    {
        [, $department, $seller, $event, $table] = $this->scenario(false);
        $this->actingAs($seller)->get(route('events.sales.index'))->assertForbidden();
        $this->actingAs($seller)->get(route('events.sales.show', $event))->assertForbidden();
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $this->saleData($department))->assertForbidden();
        $this->assertDatabaseCount('event_manual_sales', 0);
    }

    public function test_duplicate_submission_and_locked_table_do_not_sell_twice(): void
    {
        [, $department, $seller, $event, $table] = $this->scenario();
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $this->saleData($department))->assertSessionHasNoErrors();
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $this->saleData($department))->assertSessionHasErrors('table');
        $this->assertDatabaseCount('event_manual_sales', 1);
    }

    public function test_manual_sale_requires_human_confirmation_and_reference_for_pix(): void
    {
        [, $department, $seller, $event, $table] = $this->scenario();
        $data = $this->saleData($department);
        unset($data['payment_received'], $data['payment_reference']);
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]), $data)
            ->assertSessionHasErrors(['payment_received', 'payment_reference']);
        $this->assertDatabaseCount('event_manual_sales', 0);
    }

    public function test_other_organization_and_inactive_event_are_blocked(): void
    {
        [, $department, $seller, $event, $table] = $this->scenario();
        $other = User::factory()->create(['organization_id' => Organization::query()->create([
            'name' => 'Outra organização', 'is_active' => true, 'enabled_addons' => ['events'],
        ])->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($other)->get(route('events.sales.show', $event))->assertForbidden();
        $event->forceFill(['status' => Event::STATUS_FINISHED])->save();
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $this->saleData($department))->assertSessionHasErrors('table');
        $this->assertDatabaseCount('event_manual_sales', 0);
    }

    public function test_administrative_table_edit_records_actor(): void
    {
        [$organization, , , $event, $table] = $this->scenario();
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->put(route('events.tables.update', [$event, $table]), [
            'number' => 'O-001', 'capacity' => 8, 'is_active' => 1, 'is_blocked' => 0,
            'shape' => 'rectangle',
        ])->assertRedirect();
        $this->assertDatabaseHas('event_table_activities', [
            'event_table_id' => $table->id, 'user_id' => $admin->id, 'action' => 'table_updated',
        ]);
    }

    public function test_admin_can_grant_and_revoke_manual_sales_permission_for_attendant(): void
    {
        [$organization, $department, $seller, $event] = $this->scenario(false);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('settings.attendants.edit', $seller))
            ->assertOk()->assertSee('Pode acessar a página de venda manual de mesas');
        $payload = [
            'name' => $seller->name, 'email' => $seller->email, 'role' => User::ROLE_ATTENDANT,
            'is_active' => '1', 'memberships' => [$department->id => [
                'enabled' => '1', 'role' => 'attendant', 'can_manual_sell_event_tables' => '1',
            ]],
        ];
        $this->actingAs($admin)->put(route('settings.attendants.update', $seller), $payload)
            ->assertSessionHasNoErrors();
        $this->assertTrue($seller->fresh()->canAccessManualEventSales($department->id));
        $this->actingAs($seller)->get(route('events.sales.show', $event))->assertOk();
        $payload['memberships'][$department->id]['can_manual_sell_event_tables'] = '0';
        $this->actingAs($admin)->put(route('settings.attendants.update', $seller), $payload)
            ->assertSessionHasNoErrors();
        $this->assertFalse($seller->fresh()->canAccessManualEventSales($department->id));
    }

    public function test_guided_reservation_and_administrative_release_record_the_actor(): void
    {
        [$organization, $department, $seller, $event, $table] = $this->scenario();
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Teste',
            'provider' => 'evolution_go', 'instance_key' => 'manual-test',
            'base_url' => 'https://example.test', 'api_key' => 'synthetic',
            'status' => 'connected', 'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id, 'name' => 'Cliente', 'phone' => '5511999999999',
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id, 'current_department_id' => $department->id,
            'status' => 'waiting', 'priority' => 'normal', 'origin' => 'whatsapp',
        ]);
        $cart = app(EventCartService::class)->findOrCreate($conversation, $event, $seller);
        app(EventTableAllocator::class)->allocate($cart, $table->sector, 1);
        $this->assertDatabaseHas('event_table_activities', [
            'event_table_id' => $table->id, 'user_id' => $seller->id, 'action' => 'table_reserved',
        ]);
        $this->actingAs($seller)->post(route('events.sales.store', [$event, $table]),
            $this->saleData($department))->assertSessionHasErrors('table');
        $this->assertDatabaseCount('event_manual_sales', 0);
        app(EventCartService::class)->cancel($cart, 'administrative_cancel', false, $seller);
        $this->assertDatabaseHas('event_table_activities', [
            'event_table_id' => $table->id, 'user_id' => $seller->id, 'action' => 'table_released',
        ]);
    }
}
