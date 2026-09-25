<?php

namespace App\Jobs;

use App\Mail\TenantActivatedMail;
use App\Mail\TenantAdminInvitationMail;
use App\Models\Organization;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Services\Mail\PlatformBrevoMailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

class SendTenantActivationEmails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 1800];

    public function __construct(public int $organizationId, public int $administratorId, public ?string $customerEmail) {}

    public function handle(PlatformBrevoMailService $brevo): void
    {
        $organization = Organization::query()->findOrFail($this->organizationId);
        $administrator = User::query()->where('organization_id', $organization->id)->findOrFail($this->administratorId);
        $accessUrl = $this->accessUrl($organization);
        $state = OrganizationOnboarding::query()->where('organization_id', $organization->id)->first();
        if (! data_get($state?->metadata, 'activation_invitation_sent_at')
            || data_get($state?->metadata, 'activation_invitation_sent_email') !== $administrator->email) {
            $token = Password::broker()->createToken($administrator);
            $setupUrl = $accessUrl.'/reset-password/'.$token.'?email='.rawurlencode($administrator->email);
            $invitation = new TenantAdminInvitationMail($administrator, $organization, $setupUrl, $accessUrl);
            $this->send($brevo, $administrator->email, $administrator->name, $invitation);
            $this->mark('sent', [
                'activation_invitation_sent_at' => now()->toIso8601String(),
                'activation_invitation_sent_email' => $administrator->email,
            ]);
        }

        $state = $state?->fresh();
        if (! $administrator->hasVerifiedEmail()
            && (! data_get($state?->metadata, 'activation_verification_sent_at')
                || data_get($state?->metadata, 'activation_verification_sent_email') !== $administrator->email)) {
            $administrator->sendEmailVerificationNotification();
            $this->mark('sent', [
                'activation_verification_sent_at' => now()->toIso8601String(),
                'activation_verification_sent_email' => $administrator->email,
            ]);
        }

        if ($this->customerEmail && strcasecmp($this->customerEmail, $administrator->email) !== 0) {
            $confirmation = new TenantActivatedMail($organization, $administrator, $accessUrl);
            $this->send($brevo, $this->customerEmail, $organization->name, $confirmation);
            $this->mark('sent', ['activation_customer_notification_sent_at' => now()->toIso8601String()]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $state = OrganizationOnboarding::query()->where('organization_id', $this->organizationId)->first();
        if (data_get($state?->metadata, 'activation_invitation_sent_at')) {
            $administrator = User::query()->where('organization_id', $this->organizationId)->find($this->administratorId);
            $stage = $administrator?->hasVerifiedEmail() || data_get($state?->metadata, 'activation_verification_sent_at')
                ? 'activation_customer_notification_error'
                : 'activation_verification_error';
            $this->mark('sent', [$stage => $exception ? $exception::class : 'delivery_failed']);

            return;
        }

        $this->mark('failed', ['activation_invitation_error' => $exception ? $exception::class : 'delivery_failed']);
    }

    private function send(PlatformBrevoMailService $brevo, string $email, string $name, object $mailable): void
    {
        if ($brevo->isConfigured()) {
            $brevo->send($email, $name, $mailable->build()->subject, $mailable->render());

            return;
        }
        Mail::to($email)->send($mailable);
    }

    private function accessUrl(Organization $organization): string
    {
        $domain = $organization->domains()->where('is_primary', true)->where('status', 'active')->first();

        return $domain ? 'https://'.$domain->domain : rtrim((string) config('app.url'), '/');
    }

    private function mark(string $status, array $extra = []): void
    {
        $state = OrganizationOnboarding::query()->where('organization_id', $this->organizationId)->first();
        if (! $state) {
            return;
        }
        $metadata = array_merge($state->metadata ?? [], ['activation_invitation_status' => $status], $extra);
        $state->forceFill(['metadata' => $metadata, 'last_activity_at' => now()])->save();
    }
}
