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

    public function test_admin_can_create_department_with_payments_disabled_when_form_submits_default_payment_url(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->post(route('settings.departments.store'), [
                'name' => 'Contabilidade',
                'slug' => 'contabilidade',
                'sort_order' => 1,
                'is_active' => 1,
                'is_public_entry' => 1,
                'payment_enabled' => 0,
                'payment_provider' => 'asaas',
                'payment_base_url' => 'https://api.asaas.com/v3',
            ])
            ->assertRedirect(route('settings.departments.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'slug' => 'contabilidade',
            'is_public_entry' => true,
            'payment_enabled' => false,
            'payment_provider' => null,
        ]);
    }

    public function test_admin_can_change_menu_visibility_with_payments_disabled_when_form_submits_default_payment_url(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Contabilidade',
            'slug' => 'contabilidade',
            'is_active' => true,
            'is_public_entry' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->put(route('settings.departments.update', $department), [
                'name' => 'Contabilidade',
                'slug' => 'contabilidade',
                'sort_order' => 1,
                'is_active' => 1,
                'is_public_entry' => 0,
                'payment_enabled' => 0,
                'payment_provider' => 'asaas',
                'payment_base_url' => 'https://api.asaas.com/v3',
            ])
            ->assertRedirect(route('settings.departments.index'))
            ->assertSessionHasNoErrors();

        $department->refresh();

        $this->assertFalse($department->is_public_entry);
        $this->assertFalse($department->payment_enabled);
        $this->assertNull($department->payment_provider);
    }

    public function test_payment_base_url_remains_restricted_when_payments_are_enabled(): void
    {
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->put(route('settings.departments.update', $department), [
                'name' => 'Financeiro',
                'slug' => 'financeiro',
                'is_active' => 1,
                'is_public_entry' => 1,
                'payment_enabled' => 1,
                'payment_provider' => 'asaas',
                'payment_base_url' => 'https://evil.example/api',
            ])
            ->assertSessionHasErrors('payment_base_url');

        $department->refresh();

        $this->assertFalse($department->payment_enabled);
        $this->assertNull($department->payment_provider);
    }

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
        $this->assertSame(self::TEST_ABACATEPAY_API_KEY, $department->payment_credentials['api_key'] ?? null);
        $this->assertSame('new-secret', $department->payment_credentials['webhook_secret'] ?? null);
        $this->assertStringNotContainsString(self::TEST_ABACATEPAY_API_KEY, (string) $department->getRawOriginal('payment_credentials'));
        $this->assertArrayNotHasKey('api_key', $department->payment_settings);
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
            ->assertSee('name="payment_base_url"', false)
            ->assertSee('form="department-settings-form"', false)
            ->assertSee('name="payment_expires_in"', false)
            ->assertSee('name="payment_api_key"', false)
            ->assertSee('name="payment_webhook_secret"', false)
            ->assertSee('id="paymentProviderModalTrigger"', false)
            ->assertSee("jQuery(element).on('change select2:select select2:clear'", false)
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
                'payment_base_url' => 'https://api.abacatepay.com/v2',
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

    public function test_pagbank_provider_test_uses_public_key_handshake_for_pix_only_departments(): void
    {
        Http::fake([
            'https://sandbox.api.pagseguro.com/public-keys/card' => Http::response([
                'public_key' => 'pagbank-public-key',
                'created_at' => '2026-06-27T19:49:01.000-03:00',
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
            'payment_provider' => 'pagbank',
            'payment_settings' => [
                'environment' => 'sandbox',
                'base_url' => 'https://sandbox.api.pagseguro.com',
                'api_key' => 'pagbank-test-token',
                'pix_enabled' => true,
                'credit_card_enabled' => false,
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

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://sandbox.api.pagseguro.com/public-keys/card';
        });

        Http::assertNotSent(function ($request) {
            return str_ends_with($request->url(), '/orders');
        });

        $department->refresh();

        $this->assertSame('success', $department->payment_settings['last_test_status'] ?? null);
        $this->assertSame('pagbank-public-key', $department->payment_settings['card_public_key'] ?? null);
    }

    public function test_switching_payment_provider_discards_previous_provider_specific_settings(): void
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
            'payment_provider' => 'pagbank',
            'payment_settings' => [
                'environment' => 'sandbox',
                'base_url' => 'https://sandbox.api.pagseguro.com',
                'api_key' => 'pagbank-test-token',
                'webhook_secret' => 'pagbank-secret',
                'pix_enabled' => true,
                'credit_card_enabled' => true,
                'credit_card_capture' => true,
                'credit_card_installments_max' => 6,
                'credit_card_soft_descriptor' => 'ETEC EVENTO',
                'card_public_key' => 'old-public-key',
                'card_public_key_created_at' => now()->subMinute()->toIso8601String(),
                'validated_at' => now()->subMinute()->toIso8601String(),
                'last_test_status' => 'success',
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
                'payment_base_url' => 'https://api.abacatepay.com/v2',
                'payment_api_key' => self::TEST_ABACATEPAY_API_KEY,
                'payment_webhook_secret' => 'new-secret',
                'payment_expires_in' => 3600,
                'payment_default_amount' => '25,00',
                'payment_default_description' => 'Ingresso',
                'open_payment_modal' => '1',
            ])
            ->assertRedirect(route('settings.departments.edit', [
                'department' => $department,
                'open_payment_modal' => 1,
            ]));

        $department->refresh();

        $this->assertSame('abacatepay', $department->payment_provider);
        $this->assertArrayNotHasKey('environment', $department->payment_settings);
        $this->assertArrayNotHasKey('pix_enabled', $department->payment_settings);
        $this->assertArrayNotHasKey('credit_card_enabled', $department->payment_settings);
        $this->assertArrayNotHasKey('card_public_key', $department->payment_settings);
        $this->assertSame('https://api.abacatepay.com/v2', $department->payment_settings['base_url'] ?? null);
        $this->assertSame(self::TEST_ABACATEPAY_API_KEY, $department->payment_credentials['api_key'] ?? null);
    }
}
