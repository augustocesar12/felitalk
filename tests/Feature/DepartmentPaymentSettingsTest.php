<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DepartmentPaymentSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ABACATEPAY_API_KEY = 'abc_dev_WmFwDFLcZzguQy202N2h22fH';

    public function test_admin_can_update_department_payment_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->put(route('settings.departments.update', $department), [
                'name' => 'Evento',
                'slug' => 'evento',
                'sort_order' => 1,
                'is_active' => 1,
                'is_public_entry' => 1,
                'is_internal_entry' => 0,
                'is_ticket_department' => 0,
                'show_attendant_name_on_messages' => 1,
                'payment_enabled' => 1,
                'payment_provider' => 'abacatepay',
                'payment_base_url' => 'https://api.abacatepay.com/v2',
                'payment_api_key' => self::TEST_ABACATEPAY_API_KEY,
                'payment_webhook_secret' => 'new-secret',
                'payment_expires_in' => 7200,
                'payment_default_amount' => '250,00',
                'payment_default_description' => 'Inscricao feira tecnica',
                'payment_initial_message' => 'Bem-vindo ao setor do evento.',
                'payment_products' => [
                    [
                        'name' => 'Ingresso',
                        'description' => 'Entrada individual',
                        'amount' => '35,90',
                        'requires_student_context' => '0',
                        'is_active' => '1',
                        'sort_order' => '1',
                    ],
                ],
            ])
            ->assertRedirect(route('settings.departments.index'));

        $department->refresh();

        $this->assertTrue($department->payment_enabled);
        $this->assertSame('abacatepay', $department->payment_provider);
        $this->assertSame('https://api.abacatepay.com/v2', $department->payment_settings['base_url'] ?? null);
        $this->assertSame(self::TEST_ABACATEPAY_API_KEY, $department->payment_settings['api_key'] ?? null);
        $this->assertSame('new-secret', $department->payment_settings['webhook_secret'] ?? null);
        $this->assertSame(7200, $department->payment_settings['expires_in'] ?? null);
        $this->assertSame(25000, $department->payment_settings['default_amount'] ?? null);
        $this->assertSame('Inscricao feira tecnica', $department->payment_settings['default_description'] ?? null);
        $this->assertSame('Bem-vindo ao setor do evento.', $department->payment_settings['initial_message'] ?? null);
        $this->assertNotEmpty($department->payment_settings['enabled_at'] ?? null);
        $this->assertDatabaseHas('department_payment_products', [
            'department_id' => $department->id,
            'name' => 'Ingresso',
            'amount' => 3590,
        ]);
    }

    public function test_department_edit_page_binds_payment_modal_fields_to_main_form(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'abacatepay',
            'payment_settings' => [
                'base_url' => 'https://api.abacatepay.com/v2',
                'api_key' => self::TEST_ABACATEPAY_API_KEY,
                'webhook_secret' => 'saved-secret',
                'expires_in' => 3600,
            ],
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('settings.departments.edit', $department))
            ->assertOk()
            ->assertSee('id="department-settings-form"', false)
            ->assertSee('name="payment_base_url" form="department-settings-form"', false)
            ->assertSee('name="payment_expires_in" form="department-settings-form"', false)
            ->assertSee('name="payment_api_key" form="department-settings-form"', false)
            ->assertSee('name="payment_webhook_secret" form="department-settings-form"', false)
            ->assertSee('Salvar integracao');
    }

    public function test_admin_can_test_department_payment_provider(): void
    {
        Http::fake([
            'https://api.abacatepay.com/v2/webhooks/list' => Http::response([
                'data' => [],
                'success' => true,
                'error' => null,
            ], 200),
        ]);

        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'abacatepay',
            'payment_settings' => [
                'base_url' => 'https://api.abacatepay.com/v2',
                'api_key' => self::TEST_ABACATEPAY_API_KEY,
                'webhook_secret' => 'saved-secret',
            ],
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->post(route('settings.departments.test-payment-provider', $department))
            ->assertRedirect()
            ->assertSessionHas('success');

        $department->refresh();

        $this->assertSame('success', $department->payment_settings['last_test_status'] ?? null);
        $this->assertNotEmpty($department->payment_settings['validated_at'] ?? null);
    }

    public function test_updating_payment_credentials_invalidates_previous_provider_validation(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'abacatepay',
            'payment_settings' => [
                'base_url' => 'https://api.abacatepay.com/v2',
                'api_key' => self::TEST_ABACATEPAY_API_KEY,
                'webhook_secret' => 'saved-secret',
                'last_test_status' => 'success',
                'validated_at' => now()->subMinute()->toIso8601String(),
            ],
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->put(route('settings.departments.update', $department), [
                'name' => 'Evento',
                'slug' => 'evento',
                'sort_order' => 1,
                'is_active' => 1,
                'is_public_entry' => 1,
                'is_internal_entry' => 0,
                'is_ticket_department' => 0,
                'show_attendant_name_on_messages' => 1,
                'payment_enabled' => 1,
                'payment_provider' => 'abacatepay',
                'payment_base_url' => 'https://sandbox.abacatepay.com/v2',
                'payment_api_key' => self::TEST_ABACATEPAY_API_KEY,
                'payment_webhook_secret' => 'saved-secret',
                'payment_expires_in' => 7200,
                'payment_default_amount' => '250,00',
                'payment_default_description' => 'Inscricao feira tecnica',
            ])
            ->assertRedirect(route('settings.departments.index'));

        $department->refresh();

        $this->assertNull($department->payment_settings['validated_at'] ?? null);
        $this->assertNull($department->payment_settings['last_test_status'] ?? null);
    }

    public function test_failed_provider_test_generates_warning_log(): void
    {
        Log::spy();
        Http::fake([
            'https://api.abacatepay.com/v2/webhooks/list' => Http::response([
                'error' => [
                    'message' => 'Unauthorized',
                ],
            ], 401),
        ]);

        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'abacatepay',
            'payment_settings' => [
                'base_url' => 'https://api.abacatepay.com/v2',
                'api_key' => self::TEST_ABACATEPAY_API_KEY,
                'webhook_secret' => 'saved-secret',
            ],
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->post(route('settings.departments.test-payment-provider', $department))
            ->assertRedirect()
            ->assertSessionHas('error', function (string $message) {
                return str_contains($message, 'HTTP 401')
                    && str_contains($message, 'Unauthorized');
            });

        Log::shouldHaveReceived('warning')->withArgs(function ($message, array $context) use ($department) {
            return $message === 'AbacatePay payment provider test failed response.'
                && ($context['department_id'] ?? null) === $department->id
                && ($context['status'] ?? null) === 401;
        })->once();

        Log::shouldHaveReceived('warning')->withArgs(function ($message, array $context) use ($department) {
            return $message === 'Department payment provider validation failed.'
                && ($context['department_id'] ?? null) === $department->id
                && ($context['status'] ?? null) === 401;
        })->once();
    }
}
