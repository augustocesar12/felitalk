<?php

namespace App\Services\Mail;

use App\Models\User;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PlatformBrevoMailService
{
    public function isConfigured(): bool
    {
        return filled(config('services.brevo.api_key'))
            && filled(config('services.brevo.api_url'))
            && filled(config('services.brevo.from_address'));
    }

    /**
     * @return array<string, mixed>
     */
    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlContent,
        ?string $textContent = null,
    ): array {
        if (! $this->isConfigured()) {
            throw new RuntimeException('O envio de e-mail da plataforma nao esta configurado. Defina BREVO_API_KEY e BREVO_FROM_ADDRESS.');
        }

        $response = Http::timeout(20)
            ->acceptJson()
            ->withHeaders([
                'api-key' => (string) config('services.brevo.api_key'),
            ])
            ->post((string) config('services.brevo.api_url'), [
                'sender' => [
                    'name' => (string) config('services.brevo.from_name'),
                    'email' => (string) config('services.brevo.from_address'),
                ],
                'to' => [[
                    'name' => $toName,
                    'email' => $toEmail,
                ]],
                'subject' => $subject,
                'htmlContent' => $htmlContent,
                'textContent' => $textContent ?: trim(strip_tags($htmlContent)),
                'tags' => ['etec-pro', 'account'],
            ]);

        $this->ensureSuccessful($response);

        return $response->json() ?: [];
    }

    /**
     * @return array<string, mixed>
     */
    public function sendPasswordReset(User $user, string $resetUrl): array
    {
        return $this->send(
            toEmail: $user->email,
            toName: $user->name,
            subject: 'Redefinicao de senha do portal',
            htmlContent: view('emails.password-reset', compact('user', 'resetUrl'))->render(),
        );
    }

    private function ensureSuccessful(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $message = $response->json('message') ?: 'resposta HTTP '.$response->status();

        throw new RuntimeException('Falha ao enviar e-mail pela API do Brevo: '.$message);
    }
}
