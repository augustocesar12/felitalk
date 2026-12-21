<?php

namespace App\Services\Mail;

use App\Mail\AttendantWelcomeMail;
use App\Mail\BrevoTestMail;
use App\Mail\PasswordResetMail;
use App\Mail\RenderedTemplateMail;
use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Templates\MessageTemplateService;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class InstanceMailService
{
    public function __construct(
        private readonly MessageTemplateService $messageTemplateService,
        private readonly PlatformBrevoMailService $platformBrevoMailService,
    ) {}

    public function isConfigured(?WhatsappInstance $instance): bool
    {
        if (! $instance || ! $instance->mail_notifications_enabled || blank($instance->mail_from_address) || blank($instance->mail_from_name)) {
            return false;
        }

        if (($instance->mail_transport ?? 'smtp') === 'api') {
            return filled($instance->mail_api_key) && filled($instance->mail_api_url ?: config('services.brevo.api_url'));
        }

        return filled($instance->mail_host)
            && filled($instance->mail_port)
            && filled($instance->mail_username)
            && filled($instance->mail_password);
    }

    /**
     * Send a transactional customer email without falling back to a log-only transport.
     */
    public function sendDigitalRecipient(int $organizationId, string $email, string $name, string $subject, string $html): void
    {
        if ($this->platformBrevoMailService->isConfigured()) {
            $this->platformBrevoMailService->send($email, $name, $subject, $html);

            return;
        }

        $instance = $this->preferredInstanceForOrganization($organizationId);
        if ($instance) {
            $this->sendUsingInstance($instance, $email, new RenderedTemplateMail($subject, $html, $instance->organization?->name));

            return;
        }

        // Failover may silently fall back to log, so only explicit delivery transports are accepted.
        if (in_array(config('mail.default'), ['smtp', 'sendmail', 'ses', 'postmark', 'resend'], true) === false) {
            throw new RuntimeException('Configure o Brevo ou um transporte de e-mail real para entregar materiais digitais.');
        }

        Mail::to($email)->send(new RenderedTemplateMail($subject, $html));
    }

    public function sendTestEmail(WhatsappInstance $instance, string $to): void
    {
        $this->sendUsingInstance($instance, $to, new BrevoTestMail($instance));
    }

    public function sendWelcomeForUser(User $user, string $setupUrl): bool
    {
        return $this->sendForOrganizationUser($user, new AttendantWelcomeMail($user, $setupUrl));
    }

    public function sendPasswordResetForUser(User $user, string $resetUrl): bool
    {
        return $this->sendForOrganizationUser($user, new PasswordResetMail($user, $resetUrl));
    }

    public function sendForDepartment(Department $department, Mailable $mailable): bool
    {
        if (blank($department->notification_email)) {
            Log::info('Department mail skipped because notification email is empty.', [
                'department_id' => $department->id,
                'organization_id' => $department->organization_id,
            ]);

            return false;
        }

        $instance = $this->preferredInstanceForOrganization($department->organization_id);

        if ($instance) {
            $this->sendUsingInstance($instance, $department->notification_email, $mailable);
            $this->logSent('department', $department->notification_email, $instance);

            return true;
        }

        $rendered = $this->messageTemplateService->renderForMailable($department->organization_id, $mailable, $department->notification_email);
        if ($this->platformBrevoMailService->isConfigured()) {
            $this->sendUsingPlatformBrevo($department->notification_email, $department->name, $department->organization?->name, $rendered);
            $this->messageTemplateService->recordUsage(
                template: $rendered['template'],
                organizationId: $department->organization_id,
                channel: MessageTemplate::CHANNEL_EMAIL,
                purpose: $rendered['system_key'],
                recipient: $department->notification_email,
                conversation: $rendered['template'] ? ($mailable->conversation ?? null) : null,
            );

            return true;
        }

        $this->logFallbackMailer('department', $department->organization_id);
        Mail::to($department->notification_email)->send(new RenderedTemplateMail(
            $rendered['subject'],
            $rendered['body'],
            $department->organization?->name,
        ));
        $this->messageTemplateService->recordUsage(
            template: $rendered['template'],
            organizationId: $department->organization_id,
            channel: MessageTemplate::CHANNEL_EMAIL,
            purpose: $rendered['system_key'],
            recipient: $department->notification_email,
            conversation: $rendered['template'] ? ($mailable->conversation ?? null) : null,
        );
        $this->logSent('department', $department->notification_email, null);

        return $this->fallbackMailerCanDeliver();
    }

    public function preferredInstanceForOrganization(int $organizationId): ?WhatsappInstance
    {
        return WhatsappInstance::query()
            ->where('organization_id', $organizationId)
            ->where('mail_notifications_enabled', true)
            ->orderByDesc('id')
            ->get()
            ->first(fn (WhatsappInstance $instance) => $this->isConfigured($instance));
    }

    private function sendForOrganizationUser(User $user, Mailable $mailable): bool
    {
        $instance = $this->preferredInstanceForOrganization($user->organization_id);

        if ($instance) {
            $this->sendUsingInstance($instance, $user->email, $mailable);
            $this->logSent('user', $user->email, $instance);

            return true;
        }

        $rendered = $this->messageTemplateService->renderForMailable($user->organization_id, $mailable, $user->email);
        if ($this->platformBrevoMailService->isConfigured()) {
            $this->sendUsingPlatformBrevo($user->email, $user->name, $user->organization?->name, $rendered);
            $this->messageTemplateService->recordUsage(
                template: $rendered['template'],
                organizationId: $user->organization_id,
                channel: MessageTemplate::CHANNEL_EMAIL,
                purpose: $rendered['system_key'],
                recipient: $user->email,
                user: $user,
            );

            return true;
        }

        $this->logFallbackMailer('user', $user->organization_id);
        Mail::to($user->email)->send(new RenderedTemplateMail(
            $rendered['subject'],
            $rendered['body'],
            $user->organization?->name,
        ));
        $this->messageTemplateService->recordUsage(
            template: $rendered['template'],
            organizationId: $user->organization_id,
            channel: MessageTemplate::CHANNEL_EMAIL,
            purpose: $rendered['system_key'],
            recipient: $user->email,
            user: $user,
        );
        $this->logSent('user', $user->email, null);

        return $this->fallbackMailerCanDeliver();
    }

    private function sendUsingInstance(WhatsappInstance $instance, string $to, Mailable $mailable): void
    {
        $rendered = $this->messageTemplateService->renderForMailable($instance->organization_id, $mailable, $to);

        if (($instance->mail_transport ?? 'smtp') === 'api') {
            $this->sendUsingBrevoApi($instance, $to, $rendered['subject'], $this->wrapEmailHtml($instance, $rendered));
            $this->recordRenderedUsage($instance, $to, $rendered, $mailable);

            return;
        }

        $mailer = app('mail.manager')->build([
            'name' => 'brevo-instance-'.$instance->id,
            'transport' => 'smtp',
            'host' => $instance->mail_host,
            'port' => $instance->mail_port,
            'scheme' => $instance->mail_scheme ?: 'smtp',
            'username' => $instance->mail_username,
            'password' => $instance->mail_password,
            'from' => [
                'address' => $instance->mail_from_address,
                'name' => $instance->mail_from_name,
            ],
        ]);

        $mailer->to($to)->send(new RenderedTemplateMail(
            $rendered['subject'],
            $rendered['body'],
            $instance->organization?->name,
        ));
        $this->recordRenderedUsage($instance, $to, $rendered, $mailable);
    }

    private function sendUsingBrevoApi(WhatsappInstance $instance, string $to, string $subject, string $html): void
    {
        $response = Http::timeout(20)
            ->withHeaders([
                'accept' => 'application/json',
                'api-key' => (string) $instance->mail_api_key,
                'content-type' => 'application/json',
            ])
            ->post((string) ($instance->mail_api_url ?: config('services.brevo.api_url')), [
                'sender' => [
                    'name' => (string) $instance->mail_from_name,
                    'email' => (string) $instance->mail_from_address,
                ],
                'to' => [[
                    'email' => $to,
                ]],
                'subject' => $subject,
                'htmlContent' => $html,
                'textContent' => trim(strip_tags($html)),
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Falha ao enviar e-mail pela API do Brevo: '.$response->body());
        }
    }

    private function sendUsingPlatformBrevo(string $to, string $name, ?string $brandName, array $rendered): void
    {
        $html = view('emails.rendered-template', [
            'templateSubject' => $rendered['subject'],
            'templateHtml' => $rendered['body'],
            'brandName' => $brandName,
        ])->render();

        $this->platformBrevoMailService->send($to, $name, $rendered['subject'], $html);
        Log::info('Portal email accepted by platform Brevo API.', [
            'recipient_domain' => $this->domainFromEmail($to),
            'transport' => 'brevo-platform',
        ]);
    }

    private function wrapEmailHtml(WhatsappInstance $instance, array $rendered): string
    {
        return view('emails.rendered-template', [
            'templateSubject' => $rendered['subject'],
            'templateHtml' => $rendered['body'],
            'brandName' => $instance->organization?->name,
        ])->render();
    }

    private function recordRenderedUsage(WhatsappInstance $instance, string $to, array $rendered, Mailable $mailable): void
    {
        $this->messageTemplateService->recordUsage(
            template: $rendered['template'],
            organizationId: $instance->organization_id,
            channel: MessageTemplate::CHANNEL_EMAIL,
            purpose: $rendered['system_key'],
            recipient: $to,
            conversation: $mailable->conversation ?? null,
            user: $mailable->user ?? null,
            metadata: [
                'whatsapp_instance_id' => $instance->id,
            ],
        );
    }

    public function safelySendTestEmail(WhatsappInstance $instance, string $to): bool
    {
        try {
            $this->sendTestEmail($instance, $to);
            $this->logSent('test', $to, $instance);

            return true;
        } catch (Throwable $exception) {
            Log::error('Test email failed.', [
                'whatsapp_instance_id' => $instance->id,
                'organization_id' => $instance->organization_id,
                'transport' => $instance->mail_transport ?? 'smtp',
                'recipient_domain' => $this->domainFromEmail($to),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function logSent(string $scope, string $to, ?WhatsappInstance $instance): void
    {
        $transport = $instance?->mail_transport ?? config('mail.default');
        $delivered = $instance !== null || ! $this->isNonDeliveringTransport((string) $transport);

        Log::log($delivered ? 'info' : 'warning', $delivered
            ? 'Email sent by portal mail service.'
            : 'Email routed to non-delivery mail transport.', [
                'scope' => $scope,
                'recipient_domain' => $this->domainFromEmail($to),
                'whatsapp_instance_id' => $instance?->id,
                'organization_id' => $instance?->organization_id,
                'transport' => $transport,
                'delivered' => $delivered,
            ]);
    }

    private function logFallbackMailer(string $scope, int $organizationId): void
    {
        $candidate = WhatsappInstance::query()
            ->where('organization_id', $organizationId)
            ->where('mail_notifications_enabled', true)
            ->latest('id')
            ->first();

        Log::warning('Falling back to default Laravel mailer for portal email.', [
            'scope' => $scope,
            'organization_id' => $organizationId,
            'default_mailer' => config('mail.default'),
            'default_mailer_can_deliver' => $this->fallbackMailerCanDeliver(),
            'candidate_instance_id' => $candidate?->id,
            'candidate_transport' => $candidate?->mail_transport,
            'candidate_missing_fields' => $this->missingConfigurationFields($candidate),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function missingConfigurationFields(?WhatsappInstance $instance): array
    {
        if (! $instance) {
            return ['mail_notifications_enabled'];
        }

        $missing = [];

        if (! $instance->mail_notifications_enabled) {
            $missing[] = 'mail_notifications_enabled';
        }

        if (blank($instance->mail_from_address)) {
            $missing[] = 'mail_from_address';
        }

        if (blank($instance->mail_from_name)) {
            $missing[] = 'mail_from_name';
        }

        if (($instance->mail_transport ?? 'smtp') === 'api') {
            if (blank($instance->mail_api_key)) {
                $missing[] = 'mail_api_key';
            }

            if (blank($instance->mail_api_url) && blank(config('services.brevo.api_url'))) {
                $missing[] = 'mail_api_url';
            }

            return $missing;
        }

        foreach (['mail_host', 'mail_port', 'mail_username', 'mail_password'] as $field) {
            if (blank($instance->{$field})) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    private function fallbackMailerCanDeliver(): bool
    {
        return ! $this->isNonDeliveringTransport((string) config('mail.default'));
    }

    private function isNonDeliveringTransport(string $transport): bool
    {
        return in_array($transport, ['array', 'log'], true);
    }

    private function domainFromEmail(string $email): ?string
    {
        return str_contains($email, '@') ? Str::of($email)->after('@')->lower()->toString() : null;
    }
}
