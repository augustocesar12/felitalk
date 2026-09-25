<?php

namespace Tests\Feature;

use App\Mail\AccountAccessConfirmedMail;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\User;
use App\Notifications\VerifyEmailViaBrevo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class AccountRecoveryFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_link_works_without_a_login_and_does_not_rewind_onboarding(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa',
            'is_active' => true,
            'settings' => ['onboarding_status' => 'completed'],
        ]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'email_verified_at' => null]);
        $url = explode(' ', (new VerifyEmailViaBrevo)->toBrevo($user)['text'])[4];

        $this->get($url)->assertOk()->assertSee('E-mail confirmado');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame('completed', $organization->fresh()->settings['onboarding_status']);
    }

    public function test_invalid_verification_link_shows_recovery_message_instead_of_403(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], false);

        $this->get($url.'&signature=invalid')->assertBadRequest()->assertSee('Link inválido ou expirado');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_old_absolute_verification_link_remains_valid(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->get($url)->assertOk()->assertSee('E-mail confirmado');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_verification_link_works_while_another_account_is_logged_in(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $other = User::factory()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], false);

        $this->actingAs($other)->get($url)->assertOk()->assertSee('Sair e entrar na conta');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertAuthenticatedAs($other);
    }

    public function test_password_setup_confirms_account_sends_notice_and_works_with_an_existing_session(): void
    {
        Mail::fake();
        $organization = Organization::query()->create([
            'name' => 'Empresa',
            'is_active' => true,
            'settings' => ['onboarding_status' => 'email_pending'],
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'admin',
            'email_verified_at' => null,
        ]);
        $other = User::factory()->create();
        $token = Password::broker()->createToken($user);

        $this->actingAs($other)->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame('whatsapp_pending', $organization->fresh()->settings['onboarding_status']);
        Mail::assertSent(AccountAccessConfirmedMail::class, fn (AccountAccessConfirmedMail $mail) => $mail->hasTo($user->email));
    }

    public function test_account_links_cannot_be_redeemed_on_another_tenants_domain(): void
    {
        $organization = Organization::query()->create(['name' => 'Empresa A', 'is_active' => true]);
        $otherOrganization = Organization::query()->create(['name' => 'Empresa B', 'is_active' => true]);
        OrganizationDomain::query()->create([
            'organization_id' => $otherOrganization->id,
            'domain' => 'other-account.test',
            'verification_token' => str_repeat('v', 48),
            'status' => 'active',
            'ssl_status' => 'active',
        ]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'email_verified_at' => null]);
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], false);

        $this->get('https://other-account.test'.$url)->assertBadRequest();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $token = Password::broker()->createToken($user);
        $this->post('https://other-account.test/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ])->assertNotFound();
    }
}
