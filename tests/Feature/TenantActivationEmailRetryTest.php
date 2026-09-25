<?php

namespace Tests\Feature;

use App\Jobs\SendTenantActivationEmails;
use App\Models\Organization;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Notifications\VerifyEmailViaBrevo;
use App\Services\Mail\PlatformBrevoMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class TenantActivationEmailRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_delivery_retry_keeps_the_administrator_reset_token(): void
    {
        Notification::fake();
        $organization = Organization::query()->create([
            'name' => 'Cliente',
            'email' => 'customer@cliente.test',
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'email' => 'admin@cliente.test',
            'email_verified_at' => null,
        ]);
        $state = OrganizationOnboarding::query()->create([
            'organization_id' => $organization->id,
            'status' => 'not_started',
            'metadata' => [
                'activation_invitation_status' => 'queued',
                'activation_invitation_email' => $admin->email,
            ],
        ]);

        $recipients = [];
        $brevo = Mockery::mock(PlatformBrevoMailService::class);
        $brevo->shouldReceive('isConfigured')->andReturn(true);
        $brevo->shouldReceive('send')->times(3)->andReturnUsing(function (string $recipient) use (&$recipients): array {
            $recipients[] = $recipient;
            if (count($recipients) === 2) {
                throw new RuntimeException('Customer delivery failed');
            }

            return [];
        });

        $job = new SendTenantActivationEmails($organization->id, $admin->id, $organization->email);
        try {
            $job->handle($brevo);
            $this->fail('Expected the customer delivery to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Customer delivery failed', $exception->getMessage());
        }

        $tokenHash = DB::table('password_reset_tokens')->where('email', $admin->email)->value('token');
        $this->assertNotNull($tokenHash);
        $this->assertSame('sent', data_get($state->fresh()->metadata, 'activation_invitation_status'));
        $this->assertSame($admin->email, data_get($state->fresh()->metadata, 'activation_invitation_sent_email'));
        Notification::assertSentTo($admin, VerifyEmailViaBrevo::class);

        $job->handle($brevo);

        $this->assertSame([$admin->email, $organization->email, $organization->email], $recipients);
        $this->assertSame($tokenHash, DB::table('password_reset_tokens')->where('email', $admin->email)->value('token'));
        $this->assertNotNull(data_get($state->fresh()->metadata, 'activation_customer_notification_sent_at'));
        $this->assertNotNull(data_get($state->fresh()->metadata, 'activation_verification_sent_at'));
        Notification::assertSentToTimes($admin, VerifyEmailViaBrevo::class, 1);
    }
}
