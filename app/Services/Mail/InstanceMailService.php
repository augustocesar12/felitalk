<?php

namespace App\Services\Mail;

use App\Mail\AttendantWelcomeMail;
use App\Mail\BrevoTestMail;
use App\Mail\PasswordResetMail;
use App\Models\Department;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class InstanceMailService
{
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
            return false;
        }

        $instance = $this->preferredInstanceForOrganization($department->organization_id);

        if ($instance) {
            $this->sendUsingInstance($instance, $department->notification_email, $mailable);

            return true;
        }

        Mail::to($department->notification_email)->send($mailable);

        return true;
    }

    public function preferredInstanceForOrganization(int $organizationId): ?WhatsappInstance
    {
        return WhatsappInstance::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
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

            return true;
        }

        Mail::to($user->email)->send($mailable);

        return true;
    }

    private function sendUsingInstance(WhatsappInstance $instance, string $to, Mailable $mailable): void
    {
        if (($instance->mail_transport ?? 'smtp') === 'api') {
            $this->sendUsingBrevoApi($instance, $to, $mailable);

            return;
        }

        $mailer = app('mail.manager')->build([
            'name' => 'brevo-instance-' . $instance->id,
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

        $mailer->to($to)->send($mailable);
    }

    private function sendUsingBrevoApi(WhatsappInstance $instance, string $to, Mailable $mailable): void
    {
        $html = $mailable->render();
        $subject = $mailable->subject ?: 'Mensagem do portal';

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
            throw new RuntimeException('Falha ao enviar e-mail pela API do Brevo: ' . $response->body());
        }
    }
}
