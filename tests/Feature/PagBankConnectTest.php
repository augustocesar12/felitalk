<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Services\Payments\PagBankConnectService;
use App\Services\Payments\PagBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PagBankConnectTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_connects_a_pagbank_seller_account_and_tokens_are_encrypted(): void
    {
        Storage::fake('local');
        $this->configureConnect();
        [$admin, $department] = $this->adminAndDepartment();

        Http::fake([
            'https://sandbox.api.pagseguro.com/oauth2/token' => Http::response([
                'access_token' => 'seller-access-token',
                'refresh_token' => 'seller-refresh-token',
                'expires_in' => 3600,
                'account_id' => 'ACC_SELLER_1',
                'scope' => 'payments.read payments.create',
            ], 200),
        ]);

        $this->actingAs($admin)
            ->get(route('settings.departments.edit', $department))
            ->assertOk()
            ->assertSee('Não conectado')
            ->assertSee('Provedor: PagBank')
            ->assertDontSee('>Conectar</a>', false);

        $redirect = $this
            ->get(route('settings.departments.pagbank-connect.redirect', $department))
            ->assertRedirect();

        $location = $redirect->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://connect.sandbox.pagbank.com.br/oauth2/authorize?', (string) $location);
        $this->assertSame('sandbox-client-id', $query['client_id'] ?? null);
        $this->assertSame(route('settings.pagbank-connect.callback'), $query['redirect_uri'] ?? null);
        $this->assertNotEmpty($query['state'] ?? null);

        $this->get(route('settings.pagbank-connect.callback', [
            'code' => 'single-use-code',
            'state' => $query['state'],
        ]))
            ->assertRedirect(route('settings.departments.edit', $department))
            ->assertSessionHas('success');

        $department->refresh();
        $settings = $department->payment_settings;

        $this->assertSame('connected', $settings['connect_status'] ?? null);
        $this->assertSame('ACC_SELLER_1', $settings['connect_account_id'] ?? null);
        $this->assertNotSame('seller-access-token', $settings['connect_access_token'] ?? null);
        $this->assertSame('seller-access-token', Crypt::decryptString($settings['connect_access_token']));
        $this->assertSame('seller-refresh-token', Crypt::decryptString($settings['connect_refresh_token']));
        $this->assertSame('seller-access-token', app(PagBankConnectService::class)->accessToken($department));

        $homologation = $settings['connect_homologation'] ?? [];
        Storage::disk('local')->assertExists($homologation['authorization_redirect']['request_path']);
        Storage::disk('local')->assertExists($homologation['authorization_code']['request_path']);
        Storage::disk('local')->assertExists($homologation['authorization_code']['response_path']);
        $redirectLog = Storage::disk('local')->get($homologation['authorization_redirect']['request_path']);
        $tokenRequestLog = Storage::disk('local')->get($homologation['authorization_code']['request_path']);
        $tokenResponseLog = Storage::disk('local')->get($homologation['authorization_code']['response_path']);
        $this->assertStringContainsString('state=[REMOVIDO]', $redirectLog);
        $this->assertStringNotContainsString((string) $query['state'], $redirectLog);
        $this->assertStringNotContainsString('single-use-code', $tokenRequestLog);
        $this->assertStringNotContainsString('sandbox-client-secret', $tokenRequestLog);
        $this->assertStringNotContainsString('sandbox-platform-token', $tokenRequestLog);
        $this->assertStringNotContainsString('seller-access-token', $tokenResponseLog);
        $this->assertStringNotContainsString('seller-refresh-token', $tokenResponseLog);

        $this->get(route('settings.departments.pagbank-connect.homologation', [$department, 'token-response']))
            ->assertOk()
            ->assertDownload('pagbank-connect-'.$department->id.'-token-response.json');

        Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.api.pagseguro.com/oauth2/token'
            && $request->hasHeader('X_CLIENT_ID', 'sandbox-client-id')
            && $request->hasHeader('X_CLIENT_SECRET', 'sandbox-client-secret')
            && $request->hasHeader('Authorization', 'Bearer sandbox-platform-token')
            && $request['grant_type'] === 'authorization_code');
    }

    public function test_expired_pagbank_connect_token_is_refreshed_automatically(): void
    {
        Storage::fake('local');
        $this->configureConnect();
        [, $department] = $this->adminAndDepartment();
        $settings = $department->payment_settings;
        $settings['connect_status'] = 'connected';
        $settings['connect_access_token'] = Crypt::encryptString('expired-token');
        $settings['connect_refresh_token'] = Crypt::encryptString('old-refresh-token');
        $settings['connect_token_expires_at'] = now()->subMinute()->toIso8601String();
        $department->forceFill(['payment_settings' => $settings])->save();

        Http::fake([
            'https://sandbox.api.pagseguro.com/oauth2/refresh' => Http::response([
                'access_token' => 'renewed-access-token',
                'refresh_token' => 'renewed-refresh-token',
                'expires_in' => 7200,
            ], 201),
        ]);

        $this->assertSame('renewed-access-token', app(PagBankConnectService::class)->accessToken($department));

        $department->refresh();
        $this->assertSame('renewed-refresh-token', Crypt::decryptString($department->payment_settings['connect_refresh_token']));
        $homologation = $department->payment_settings['connect_homologation']['refresh'] ?? [];
        Storage::disk('local')->assertExists($homologation['request_path']);
        Storage::disk('local')->assertExists($homologation['response_path']);
        $this->assertStringNotContainsString('old-refresh-token', Storage::disk('local')->get($homologation['request_path']));
        $this->assertStringNotContainsString('renewed-access-token', Storage::disk('local')->get($homologation['response_path']));
        $this->assertStringNotContainsString('renewed-refresh-token', Storage::disk('local')->get($homologation['response_path']));
        Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.api.pagseguro.com/oauth2/refresh'
            && $request['refresh_token'] === 'old-refresh-token');
    }

    public function test_pagbank_modal_registers_application_and_saves_encrypted_credentials(): void
    {
        Storage::fake('local');
        config([
            'services.pagbank.connect_redirect_uri' => null,
            'services.pagbank.connect.sandbox' => [
                'client_id' => null,
                'client_secret' => null,
                'platform_token' => null,
                'authorize_url' => 'https://connect.sandbox.pagbank.com.br/oauth2/authorize',
            ],
        ]);
        [$admin, $department] = $this->adminAndDepartment();

        Http::fake([
            'https://sandbox.api.pagseguro.com/oauth2/application' => Http::response([
                'client_id' => 'created-client-id',
                'client_secret' => 'created-client-secret',
                'account_id' => 'platform-account-id',
            ], 201),
        ]);

        $this->actingAs($admin)
            ->get(route('settings.departments.edit', $department))
            ->assertOk()
            ->assertDontSee('Obter Client ID e salvar');

        $this->post(route('settings.departments.pagbank-connect.application.store', $department), [
            'pagbank_application_name' => 'Plataforma ETEC',
            'pagbank_application_description' => 'Plataforma SaaS de pagamentos',
            'pagbank_application_site' => 'https://atendimento.example.com',
            'pagbank_application_logo' => 'https://atendimento.example.com/logo.png',
            'pagbank_platform_token' => 'platform-token-from-modal',
        ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $application = $department->organization->fresh()->settings['payment_providers']['pagbank']['applications']['sandbox'];
        $this->assertSame('created-client-id', $application['client_id']);
        $this->assertSame('created-client-secret', Crypt::decryptString($application['client_secret']));
        $this->assertSame('platform-token-from-modal', Crypt::decryptString($application['platform_token']));
        $this->assertTrue(app(PagBankConnectService::class)->isConfigured($department->fresh()));
        Storage::disk('local')->assertExists($application['local_homologation']['request_path']);
        Storage::disk('local')->assertExists($application['local_homologation']['response_path']);
        $applicationRequest = Storage::disk('local')->get($application['local_homologation']['request_path']);
        $applicationResponse = Storage::disk('local')->get($application['local_homologation']['response_path']);
        $this->assertStringNotContainsString('platform-token-from-modal', $applicationRequest);
        $this->assertStringNotContainsString('created-client-secret', $applicationResponse);

        $this->get(route('settings.departments.edit', $department))
            ->assertOk()
            ->assertDontSee('Homologação Connect:')
            ->assertDontSee('Aplicação request')
            ->assertDontSee('Aplicação response');

        $this->get(route('settings.departments.pagbank-connect.redirect', $department))
            ->assertRedirectContains('client_id=created-client-id');

        $this->post(route('settings.departments.pagbank-connect.application.store', $department), [
            'pagbank_platform_token' => 'token-that-must-not-create-another-application',
        ])
            ->assertRedirect()
            ->assertSessionHas('success', 'A aplicação Connect deste ambiente já está registrada. O Client ID existente foi mantido.');

        Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.api.pagseguro.com/oauth2/application'
            && $request->hasHeader('Authorization', 'Bearer platform-token-from-modal')
            && $request['redirect_uri'] === route('settings.pagbank-connect.callback'));
        Http::assertSentCount(1);
    }

    public function test_system_creates_connect_application_from_saved_pagbank_token_with_automatic_metadata(): void
    {
        Storage::fake('local');
        config([
            'app.name' => 'Plataforma ETEC',
            'app.url' => 'https://atendimento.example.com',
            'services.pagbank.connect_redirect_uri' => null,
            'services.pagbank.connect.sandbox' => [
                'client_id' => null,
                'client_secret' => null,
                'platform_token' => null,
                'authorize_url' => 'https://connect.sandbox.pagbank.com.br/oauth2/authorize',
            ],
        ]);
        URL::forceRootUrl('https://atendimento.example.com');
        [$admin, $department] = $this->adminAndDepartment();
        $department->forceFill([
            'payment_credentials' => ['api_key' => 'saved-pagbank-platform-token'],
        ])->save();

        Http::fake([
            'https://sandbox.api.pagseguro.com/oauth2/application' => Http::response([
                'client_id' => 'automatic-client-id',
                'client_secret' => 'automatic-client-secret',
                'account_id' => 'automatic-platform-account-id',
            ], 201),
        ]);

        $this->actingAs($admin)
            ->post(route('settings.departments.pagbank-connect.application.store', $department))
            ->assertRedirect()
            ->assertSessionHas('success', 'Client ID e Client Secret obtidos no PagBank e armazenados com segurança. Agora conecte a conta vendedora.');

        $application = $department->organization->fresh()->settings['payment_providers']['pagbank']['applications']['sandbox'];
        $this->assertSame('automatic-client-id', $application['client_id']);
        $this->assertSame('automatic-client-secret', Crypt::decryptString($application['client_secret']));
        $this->assertSame('saved-pagbank-platform-token', Crypt::decryptString($application['platform_token']));
        $this->assertSame('Plataforma ETEC', $application['name']);
        $this->assertSame('https://atendimento.example.com', $application['site']);
        $this->assertSame('https://atendimento.example.com/images/pagbank-connect-logo.svg', $application['logo']);

        Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.api.pagseguro.com/oauth2/application'
            && $request->hasHeader('Authorization', 'Bearer saved-pagbank-platform-token')
            && $request['name'] === 'Plataforma ETEC'
            && $request['site'] === 'https://atendimento.example.com'
            && $request['logo'] === 'https://atendimento.example.com/images/pagbank-connect-logo.svg');

        $this->get(route('settings.departments.edit', $department))
            ->assertOk()
            ->assertDontSee('Client ID: automatic-client-id');
    }

    public function test_pagbank_homologation_keeps_using_the_direct_token_when_connect_tokens_exist(): void
    {
        [, $department] = $this->adminAndDepartment();
        $settings = $department->payment_settings;
        $settings['api_key'] = 'direct-homologation-token';
        $settings['connect_status'] = 'connected';
        $settings['connect_access_token'] = Crypt::encryptString('stored-connect-token');
        $settings['connect_token_expires_at'] = now()->addHour()->toIso8601String();
        $department->forceFill(['payment_settings' => $settings])->save();

        $resolved = app(PagBankService::class)->settings($department->fresh());

        $this->assertSame('direct', $resolved['credential_mode']);
        $this->assertSame('direct-homologation-token', $resolved['api_key']);
    }

    private function configureConnect(): void
    {
        config([
            'services.pagbank.connect_redirect_uri' => null,
            'services.pagbank.connect.sandbox' => [
                'client_id' => 'sandbox-client-id',
                'client_secret' => 'sandbox-client-secret',
                'platform_token' => 'sandbox-platform-token',
                'authorize_url' => 'https://connect.sandbox.pagbank.com.br/oauth2/authorize',
            ],
        ]);
    }

    /** @return array{User, Department} */
    private function adminAndDepartment(): array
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
                'pix_enabled' => true,
            ],
        ]);
        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        return [$admin, $department];
    }
}
