<?php

namespace Tests\Feature;

use App\Models\MetaEmbeddedSignupSetting;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MetaEmbeddedSignupTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_configures_global_meta_application_with_encrypted_secrets(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'organization_id' => null]);

        $this->actingAs($admin)->put(route('platform.meta.update'), [
            'app_id' => '123456789012345',
            'app_secret' => 'meta-app-secret-with-safe-length',
            'configuration_id' => '998877665544332',
            'business_id' => '112233445566778',
            'system_user_token' => 'system-user-token-with-safe-length',
            'graph_version' => 'v23.0',
            'is_active' => '1',
        ])->assertRedirect()->assertSessionHas('success');

        $setting = MetaEmbeddedSignupSetting::query()->firstOrFail();
        $this->assertSame('meta-app-secret-with-safe-length', $setting->app_secret);
        $this->assertSame('system-user-token-with-safe-length', $setting->system_user_token);
        $this->assertTrue($setting->is_active);
        $this->assertSame(64, strlen($setting->verify_token));

        $raw = DB::table('meta_embedded_signup_settings')->first();
        $this->assertStringNotContainsString('meta-app-secret-with-safe-length', $raw->app_secret);
        $this->assertStringNotContainsString('system-user-token-with-safe-length', $raw->system_user_token);
    }

    public function test_client_receives_only_public_signup_configuration(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();

        $response = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))
            ->assertOk()
            ->assertJsonPath('app_id', '123456789012345')
            ->assertJsonPath('configuration_id', '998877665544332')
            ->assertJsonStructure(['graph_version', 'onboarding_token']);

        $response->assertJsonMissing(['app_secret' => 'meta-app-secret-with-safe-length']);
        $this->assertSame(64, strlen($response->json('onboarding_token')));
    }

    public function test_client_records_sanitized_meta_signup_diagnostics_for_its_tenant(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();

        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.diagnostics'), [
            'attempt_id' => 'attempt-123',
            'stage' => 'oauth_callback',
            'oauth_status' => 'unknown',
            'has_auth_response' => false,
            'has_code' => false,
            'code' => 'authorization-code-must-not-be-stored',
            'payload' => ['access_token' => 'token-must-not-be-stored'],
        ])->assertNoContent();

        $audit = PlatformAuditLog::query()->where('action', 'whatsapp.meta.signup_diagnostic')->sole();
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame($user->organization_id, $audit->organization_id);
        $this->assertSame('oauth_callback', $audit->metadata['stage']);
        $this->assertSame('unknown', $audit->metadata['oauth_status']);
        $this->assertFalse($audit->metadata['has_auth_response']);
        $this->assertFalse($audit->metadata['has_code']);
        $this->assertSame('544332', $audit->metadata['configuration_id_suffix']);
        $this->assertStringNotContainsString('authorization-code-must-not-be-stored', json_encode($audit->metadata));
        $this->assertStringNotContainsString('token-must-not-be-stored', json_encode($audit->metadata));
    }

    public function test_meta_signup_diagnostics_reject_unknown_values_and_non_managers(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();

        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.diagnostics'), [
            'attempt_id' => 'attempt-123',
            'stage' => 'payload_dump',
            'oauth_status' => 'secret-status',
        ])->assertUnprocessable()->assertJsonValidationErrors(['stage', 'oauth_status']);

        $member = User::factory()->create([
            'organization_id' => $user->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $this->actingAs($member)->postJson(route('settings.whatsapp.meta.diagnostics'), [
            'attempt_id' => 'attempt-456',
            'stage' => 'signup_started',
        ])->assertForbidden();

        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    public function test_super_admin_manually_registers_platform_phone_for_meta_review(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'organization_id' => null]);
        $setting = $this->metaSetting();
        $setting->update(['system_user_token' => 'platform-system-user-token-with-safe-length']);

        Http::fake([
            'https://graph.facebook.com/v23.0/112233445566778/owned_whatsapp_business_accounts*' => Http::response(['data' => [[
                'id' => '445566778899',
                'name' => 'ERPro WhatsApp',
            ]]]),
            'https://graph.facebook.com/v23.0/445566778899/phone_numbers*' => Http::response(['data' => [[
                'id' => '998800112233',
                'display_phone_number' => '+55 11 99999-0000',
                'verified_name' => 'ERPro',
                'quality_rating' => 'GREEN',
                'code_verification_status' => 'VERIFIED',
            ]]]),
            'https://graph.facebook.com/v23.0/998800112233/verify_code*' => Http::response(['success' => true]),
            'https://graph.facebook.com/v23.0/998800112233/register*' => Http::response(['success' => true]),
            'https://graph.facebook.com/v23.0/445566778899/subscribed_apps*' => Http::response(['success' => true]),
        ]);

        $this->actingAs($admin)->post(route('platform.meta.platform-phone.register'), [
            'waba_id' => '445566778899',
            'phone_number_id' => '998800112233',
            'verification_code' => '482731',
            'two_step_pin' => '739201',
        ])->assertRedirect()->assertSessionHas('success');

        $setting->refresh();
        $this->assertSame('445566778899', $setting->platform_waba_id);
        $this->assertSame('998800112233', $setting->platform_phone_number_id);
        $this->assertSame('5511999990000', $setting->platform_phone_number);
        $this->assertSame('ERPro', $setting->platform_verified_name);
        $this->assertSame('739201', $setting->platform_two_step_pin);
        $this->assertSame('success', $setting->platform_phone_last_status);
        $this->assertNotNull($setting->platform_phone_registered_at);

        $rawPin = DB::table('meta_embedded_signup_settings')->where('id', $setting->id)->value('platform_two_step_pin');
        $this->assertStringNotContainsString('739201', $rawPin);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'meta.platform_phone.registered']);

        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/998800112233/register'
            && $request['messaging_product'] === 'whatsapp'
            && $request['pin'] === '739201');
        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/998800112233/verify_code'
            && $request['code'] === '482731');
    }

    public function test_super_admin_requests_platform_phone_verification_by_sms(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'organization_id' => null]);
        $setting = $this->metaSetting();
        $setting->update(['system_user_token' => 'platform-system-user-token-with-safe-length']);

        Http::fake([
            'https://graph.facebook.com/v23.0/112233445566778/owned_whatsapp_business_accounts*' => Http::response([
                'data' => [['id' => '445566778899', 'name' => 'ERPro WhatsApp']],
            ]),
            'https://graph.facebook.com/v23.0/445566778899/phone_numbers*' => Http::response(['data' => [[
                'id' => '998800112233',
                'display_phone_number' => '+55 11 99999-0000',
                'verified_name' => 'ERPro',
                'quality_rating' => 'UNKNOWN',
                'code_verification_status' => 'NOT_VERIFIED',
            ]]]),
            'https://graph.facebook.com/v23.0/998800112233/request_code*' => Http::response(['success' => true]),
        ]);

        $this->actingAs($admin)->post(route('platform.meta.platform-phone.request-code'), [
            'waba_id' => '445566778899',
            'phone_number_id' => '998800112233',
            'code_method' => 'SMS',
        ])->assertRedirect()->assertSessionHas('success');

        $setting->refresh();
        $this->assertSame('verification_pending', $setting->platform_phone_last_status);
        $this->assertSame('998800112233', $setting->platform_phone_number_id);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'meta.platform_phone.verification_requested']);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/998800112233/request_code'
            && $request['code_method'] === 'SMS'
            && $request['locale'] === 'pt_BR');
    }

    public function test_manual_registration_rejects_waba_not_owned_by_platform_business(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'organization_id' => null]);
        $setting = $this->metaSetting();
        $setting->update(['system_user_token' => 'platform-system-user-token-with-safe-length']);

        Http::fake([
            'https://graph.facebook.com/v23.0/112233445566778/owned_whatsapp_business_accounts*' => Http::response([
                'data' => [['id' => '111111111111']],
            ]),
        ]);

        $this->actingAs($admin)->post(route('platform.meta.platform-phone.register'), [
            'waba_id' => '445566778899',
            'phone_number_id' => '998800112233',
            'two_step_pin' => '739201',
        ])->assertRedirect()->assertSessionHasErrors('platform_phone');

        $this->assertSame('failed', $setting->fresh()->platform_phone_last_status);
        Http::assertSentCount(1);
    }

    #[DataProvider('channelNames')]
    public function test_client_connects_meta_account_without_pasting_credentials(?string $name, string $expected): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Http::fake([
            'https://graph.facebook.com/v23.0/oauth/access_token*' => Http::response([
                'access_token' => 'customer-authorized-access-token',
                'expires_in' => 5184000,
            ]),
            'https://graph.facebook.com/v23.0/445566778899/phone_numbers*' => Http::response(['data' => [[
                'id' => '998800112233',
                'display_phone_number' => '+55 11 99999-0000',
                'verified_name' => 'Cliente Exemplo',
                'quality_rating' => 'GREEN',
                'code_verification_status' => 'VERIFIED',
            ]]]),
            'https://graph.facebook.com/v23.0/998800112233/register*' => Http::response(['success' => true]),
            'https://graph.facebook.com/v23.0/445566778899/subscribed_apps*' => Http::response(['success' => true]),
        ]);

        $token = $this->actingAs($user)
            ->getJson(route('settings.whatsapp.meta.configuration'))
            ->json('onboarding_token');

        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'one-time-authorization-code',
            'waba_id' => '445566778899',
            'phone_number_id' => '998800112233',
            'onboarding_token' => $token,
            'name' => $name,
        ])->assertOk()->assertJsonPath('message', 'WhatsApp conectado diretamente à Meta com sucesso.');

        $instance = WhatsappInstance::query()->firstOrFail();
        $this->assertSame($expected, $instance->name);
        $this->assertSame('Cliente Exemplo', $instance->settings['cloud_api_verified_name']);
        $this->assertSame($user->organization_id, $instance->organization_id);
        $this->assertSame('whatsapp_cloud_api', $instance->provider);
        $this->assertSame('connected', $instance->status);
        $this->assertSame('customer-authorized-access-token', $instance->cloudApiAccessToken());
        $this->assertSame('998800112233', $instance->cloudApiPhoneNumberId());
        $this->assertSame('445566778899', $instance->cloudApiBusinessAccountId());
        $this->assertSame('cloud_api', $instance->settings['cloud_api_connection_mode']);
        $this->assertSame('embedded_signup', $instance->settings['cloud_api_authorization_flow']);
        $this->assertSame('completed', $user->organization->fresh()->settings['onboarding_status']);

        $raw = DB::table('whatsapp_instances')->where('id', $instance->id)->value('settings');
        $this->assertStringNotContainsString('customer-authorized-access-token', $raw);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/998800112233/register'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/445566778899/subscribed_apps'));

        // Reauthorization and an already-connected repeat must not rename the channel.
        foreach (['disconnected', 'connected'] as $status) {
            $this->travel(61)->seconds();
            $instance->update(['status' => $status]);
            $nextToken = $this->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
            $this->postJson(route('settings.whatsapp.meta.connect'), [
                'code' => 'new-authorization-code', 'waba_id' => '445566778899',
                'phone_number_id' => '998800112233', 'onboarding_token' => $nextToken,
                'name' => 'Não substituir',
            ])->assertOk();
            $this->assertSame($expected, $instance->fresh()->name);
            $this->assertDatabaseCount('whatsapp_instances', 1);
        }
        Http::assertNotSent(fn ($request) => isset($request->data()['name']));
    }

    public static function channelNames(): array
    {
        return [
            'legacy' => [null, 'WhatsApp Meta · Cliente Exemplo'],
            'blank' => ['   ', 'WhatsApp Meta · Cliente Exemplo'],
            'custom' => ['  Comercial São Paulo  ', 'Comercial São Paulo'],
            'maximum length' => [str_repeat('á', 255), str_repeat('á', 255)],
        ];
    }

    public function test_invalid_channel_names_do_not_consume_authorization_or_call_meta(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Http::fake();
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        foreach ([str_repeat('á', 256), ['invalid']] as $name) {
            $this->postJson(route('settings.whatsapp.meta.connect'), [
                'code' => 'code', 'waba_id' => '445566778899', 'phone_number_id' => '998800112233',
                'onboarding_token' => $token, 'name' => $name,
            ])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_instances', 0);
        $this->assertTrue(app(OnboardingManager::class)
            ->consumeMetaAuthorization($user->organization, $token));
    }

    public function test_coexistence_resolves_one_business_app_number_without_registration_or_pin(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'private-coexistence-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [
                ['id' => '111', 'display_phone_number' => '+55 11 91111-1111', 'is_on_biz_app' => false],
                ['id' => '222', 'display_phone_number' => '+55 11 92222-2222', 'is_on_biz_app' => true, 'verified_name' => 'Empresa'],
            ]]),
            '*/445566778899/subscribed_apps*' => Http::response(['success' => true]),
        ]);
        Log::spy();
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $this->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'private-authorization-code', 'waba_id' => '445566778899',
            'connection_mode' => 'coexistence', 'onboarding_token' => $token,
            'name' => 'Suporte Business App',
        ])->assertOk();

        $instance = WhatsappInstance::query()->sole();
        $this->assertSame('222', $instance->cloudApiPhoneNumberId());
        $this->assertSame('Suporte Business App', $instance->name);
        $this->assertSame('coexistence', $instance->settings['cloud_api_connection_mode']);
        $this->assertSame('embedded_signup', $instance->settings['cloud_api_authorization_flow']);
        $this->assertArrayNotHasKey('cloud_api_two_step_pin', $instance->settings);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/445566778899/subscribed_apps'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_coexistence_rejects_ambiguous_numbers_without_registering(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Log::spy();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'private-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [
                ['id' => '111', 'is_on_biz_app' => true], ['id' => '222', 'is_on_biz_app' => true],
            ]]),
        ]);
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $response = $this->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'private-code', 'waba_id' => '445566778899',
            'connection_mode' => 'coexistence', 'onboarding_token' => $token,
        ])->assertStatus(422);
        $this->assertStringContainsString('único telefone', $response->json('message'));
        $this->assertDatabaseCount('whatsapp_instances', 0);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'Meta Embedded Signup connection failed.'
            && ! str_contains(json_encode($context), 'private-code')
            && ! str_contains(json_encode($context), 'private-token')
        )->once();
    }

    public function test_coexistence_accepts_a_single_number_when_graph_omits_business_app_field(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'private-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [['id' => '222']]]),
            '*/445566778899/subscribed_apps*' => Http::response(['success' => true]),
        ]);
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $this->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'private-code', 'waba_id' => '445566778899',
            'connection_mode' => 'coexistence', 'onboarding_token' => $token,
        ])->assertOk();
        $this->assertSame('222', WhatsappInstance::query()->sole()->cloudApiPhoneNumberId());
    }

    public function test_coexistence_falls_back_when_graph_rejects_business_app_field(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/access_token')) {
                return Http::response(['access_token' => 'private-token']);
            }
            if (str_contains($request->url(), '/phone_numbers')) {
                return str_contains($request->url(), 'is_on_biz_app')
                    ? Http::response(['error' => ['code' => 100, 'message' => 'Unknown field is_on_biz_app']], 400)
                    : Http::response(['data' => [['id' => '222']]]);
            }

            return Http::response(['success' => true]);
        });
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $this->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'private-code', 'waba_id' => '445566778899',
            'connection_mode' => 'coexistence', 'onboarding_token' => $token,
        ])->assertOk();
        $this->assertSame('222', WhatsappInstance::query()->sole()->cloudApiPhoneNumberId());
        Http::assertSentCount(4);
    }

    public function test_coexistence_phone_cannot_be_claimed_by_another_tenant(): void
    {
        $owner = $this->tenantAdmin();
        $other = $this->tenantAdmin();
        $this->metaSetting();
        WhatsappInstance::query()->create([
            'organization_id' => $owner->organization_id, 'name' => 'Existing Meta',
            'provider' => 'whatsapp_cloud_api', 'instance_key' => 'existing-meta',
            'base_url' => 'https://graph.facebook.com', 'api_key' => '',
            'status' => 'connected', 'is_active' => true,
            'settings' => ['cloud_api_phone_number_id' => '222'],
        ]);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'private-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [['id' => '222', 'is_on_biz_app' => true]]]),
        ]);
        $token = $this->actingAs($other)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $this->postJson(route('settings.whatsapp.meta.connect'), [
            'code' => 'private-code', 'waba_id' => '445566778899',
            'connection_mode' => 'coexistence', 'onboarding_token' => $token,
        ])->assertStatus(422)->assertSee('outra empresa');
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));
    }

    public function test_cloud_api_requires_phone_and_connection_mode_is_validated(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $base = ['code' => 'private-code', 'waba_id' => '445566778899', 'onboarding_token' => $token];
        $this->postJson(route('settings.whatsapp.meta.connect'), $base + ['connection_mode' => 'cloud_api'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone_number_id');
        $this->postJson(route('settings.whatsapp.meta.connect'), $base + ['connection_mode' => 'embedded_signup'])
            ->assertUnprocessable()->assertJsonValidationErrors('connection_mode');
        Http::assertNothingSent();
    }

    public function test_signup_nonce_is_single_use(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $payload = ['code' => 'code', 'waba_id' => '123', 'phone_number_id' => '456', 'connection_mode' => 'cloud_api', 'onboarding_token' => $token];

        Http::fake(['*' => Http::response(['error' => ['message' => 'invalid']], 400)]);
        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertStatus(422);
        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertStatus(419);
    }

    public function test_repeated_callback_for_an_existing_tenant_phone_is_idempotent(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        WhatsappInstance::query()->create([
            'organization_id' => $user->organization_id,
            'name' => 'WhatsApp Meta',
            'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-existing',
            'base_url' => 'https://graph.facebook.com',
            'api_key' => '',
            'status' => 'connected',
            'is_active' => true,
            'settings' => ['cloud_api_phone_number_id' => '998800112233'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'new-authorized-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [['id' => '998800112233', 'display_phone_number' => '5511999998598']]]),
            '*/998800112233/register' => Http::response(['success' => true]),
            '*/445566778899/subscribed_apps' => Http::response(['success' => true]),
        ]);
        $token = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $payload = ['code' => 'already-used-code', 'waba_id' => '445566778899', 'phone_number_id' => '998800112233', 'connection_mode' => 'cloud_api', 'onboarding_token' => $token];

        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertOk();
        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertOk();

        $this->assertSame(1, WhatsappInstance::query()->where('provider', 'whatsapp_cloud_api')->count());
        Http::assertSentCount(4); // One verified authorization; replay adds no provider operation.
    }

    public function test_meta_managed_credentials_are_hidden_and_preserved_when_editing_preferences(): void
    {
        $user = $this->tenantAdmin();
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $user->organization_id,
            'name' => 'WhatsApp Meta',
            'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-managed',
            'base_url' => 'https://graph.facebook.com',
            'api_key' => '',
            'phone_number' => '5511999990000',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'cloud_api_connection_mode' => 'embedded_signup',
                'cloud_api_access_token' => 'enc::'.Crypt::encryptString('protected-access-token'),
                'cloud_api_app_secret' => 'enc::'.Crypt::encryptString('protected-app-secret'),
                'cloud_api_verify_token' => 'protected-verify-token',
                'cloud_api_phone_number_id' => '998800112233',
                'cloud_api_business_account_id' => '445566778899',
                'cloud_api_version' => 'v23.0',
            ],
        ]);

        $this->actingAs($user)->get(route('settings.whatsapp-instances.edit', $instance))
            ->assertOk()
            ->assertSee('Conexão gerenciada pela Meta')
            ->assertDontSee('protected-verify-token')
            ->assertDontSee('protected-access-token');

        $this->actingAs($user)->put(route('settings.whatsapp-instances.update', $instance), [
            'name' => 'Canal oficial',
            'provider' => 'evolution_go',
            'instance_key' => 'tampered-key',
            'base_url' => 'https://attacker.example.test',
            'api_key' => 'tampered-secret',
            'phone_number' => '5500000000000',
            'status' => 'error',
            'is_active' => '0',
            'cloud_api_access_token' => 'tampered-token',
            'cloud_api_phone_number_id' => '111',
            'cloud_api_business_account_id' => '222',
            'cloud_api_verify_token' => 'tampered-verify',
            'cloud_api_app_secret' => 'tampered-app-secret',
        ])->assertRedirect(route('settings.whatsapp-instances.index'));

        $instance->refresh();
        $this->assertSame('Canal oficial', $instance->name);
        $this->assertSame('whatsapp_cloud_api', $instance->provider);
        $this->assertSame('meta-managed', $instance->instance_key);
        $this->assertSame('https://graph.facebook.com', $instance->base_url);
        $this->assertSame('5511999990000', $instance->phone_number);
        $this->assertSame('connected', $instance->status);
        $this->assertTrue($instance->is_active);
        $this->assertSame('protected-access-token', $instance->cloudApiAccessToken());
        $this->assertSame('998800112233', $instance->cloudApiPhoneNumberId());
        $this->assertSame('445566778899', $instance->cloudApiBusinessAccountId());
        $this->assertSame('protected-verify-token', $instance->cloudApiVerifyToken());
    }

    public function test_global_verify_token_validates_webhook_before_first_client_connection(): void
    {
        $setting = $this->metaSetting();

        $this->get(route('webhooks.whatsapp-cloud-api', [
            'hub_mode' => 'subscribe',
            'hub_verify_token' => $setting->verify_token,
            'hub_challenge' => 'challenge-123',
        ]))->assertOk()->assertSeeText('challenge-123');
    }

    public function test_connected_coexistence_channel_renews_consent_in_place_instead_of_reusing_old_token(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        $instance = WhatsappInstance::create([
            'organization_id' => $user->organization_id, 'name' => 'Meu canal', 'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-existing', 'api_key' => '', 'base_url' => 'https://graph.facebook.com',
            'phone_number' => '5511999998598', 'status' => 'connected', 'is_active' => true,
            'settings' => ['cloud_api_phone_number_id' => '222', 'cloud_api_access_token' => 'enc::'.Crypt::encryptString('old-token'),
                'cloud_api_connection_mode' => 'coexistence', 'cloud_api_authorization_flow' => 'embedded_signup'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'fresh-private-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [['id' => '222', 'display_phone_number' => '+55 11 99999-8598', 'is_on_biz_app' => true]]]),
            '*/445566778899/subscribed_apps*' => Http::response(['success' => true]),
        ]);
        $grant = $this->actingAs($user)->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $payload = ['code' => 'new-code', 'waba_id' => '445566778899', 'phone_number_id' => '222',
            'connection_mode' => 'coexistence', 'onboarding_token' => $grant, 'name' => 'Do not rename'];
        $this->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $instance->id);
        $instance->refresh();
        $this->assertSame('fresh-private-token', $instance->cloudApiAccessToken());
        $this->assertSame('Meu canal', $instance->name);
        $this->assertSame('5511999998598', $instance->phone_number);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/register') || str_contains($request->url(), '/messages'));
        $this->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $instance->id);
        Http::assertSentCount(3);
    }

    public function test_connected_channel_cannot_bypass_expired_grant_or_overwrite_identity(): void
    {
        $user = $this->tenantAdmin();
        $this->metaSetting();
        $instance = WhatsappInstance::create([
            'organization_id' => $user->organization_id, 'name' => 'Original', 'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-existing', 'api_key' => '', 'base_url' => 'https://graph.facebook.com',
            'phone_number' => '5511999998598', 'status' => 'connected', 'is_active' => true,
            'settings' => ['cloud_api_phone_number_id' => '222', 'cloud_api_access_token' => 'old-token',
                'cloud_api_connection_mode' => 'coexistence', 'cloud_api_authorization_flow' => 'embedded_signup'],
        ]);
        $settings = $instance->settings;
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'fresh-token']),
            '*/445566778899/phone_numbers*' => Http::response(['data' => [['id' => '222', 'display_phone_number' => '+55 11 99999-0000', 'is_on_biz_app' => true]]]),
        ]);
        $payload = ['code' => 'new-code', 'waba_id' => '445566778899', 'phone_number_id' => '222', 'connection_mode' => 'coexistence', 'onboarding_token' => str_repeat('x', 64)];
        $this->actingAs($user)->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertStatus(419);
        Http::assertNothingSent();
        $payload['onboarding_token'] = $this->getJson(route('settings.whatsapp.meta.configuration'))->json('onboarding_token');
        $this->postJson(route('settings.whatsapp.meta.connect'), $payload)->assertUnprocessable()->assertJsonPath('message', 'A autorização retornou outro número para este canal. O histórico foi preservado; revise a conta selecionada na Meta.');
        $this->assertSame($settings, $instance->fresh()->settings);
        $this->assertSame('5511999998598', $instance->fresh()->phone_number);
        Http::assertSentCount(2);
    }

    private function tenantAdmin(): User
    {
        $organization = Organization::query()->create([
            'name' => 'Cliente Exemplo',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        return User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
    }

    private function metaSetting(): MetaEmbeddedSignupSetting
    {
        return MetaEmbeddedSignupSetting::query()->create([
            'app_id' => '123456789012345',
            'app_secret' => 'meta-app-secret-with-safe-length',
            'configuration_id' => '998877665544332',
            'business_id' => '112233445566778',
            'verify_token' => str_repeat('v', 64),
            'graph_version' => 'v23.0',
            'is_active' => true,
        ]);
    }
}
