<?php

namespace App\Services\Templates;

use App\Mail\AttendantWelcomeMail;
use App\Mail\BrevoTestMail;
use App\Mail\DepartmentInternalConversationMail;
use App\Mail\PasswordResetMail;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\MessageTemplateUsage;
use App\Models\User;
use App\Services\WhatsApp\MessageVariableService;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class MessageTemplateService
{
    public function __construct(
        private readonly MessageVariableService $messageVariableService,
    ) {
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function systemTemplateCatalog(): array
    {
        return [
            'email.password_reset' => [
                'channel' => MessageTemplate::CHANNEL_EMAIL,
                'name' => 'Redefinicao de senha',
                'category' => 'Acesso',
                'subject' => 'Redefinicao de senha do portal',
                'body' => "<h1>Redefinicao de senha</h1>\n<p>Ola, {{user_name}}.</p>\n<p>Recebemos uma solicitacao para redefinir sua senha no portal.</p>\n<p><a href=\"{{reset_url}}\">Redefinir senha</a></p>\n<p>Se voce nao solicitou essa alteracao, ignore este e-mail.</p>",
            ],
            'email.attendant_welcome' => [
                'channel' => MessageTemplate::CHANNEL_EMAIL,
                'name' => 'Boas-vindas ao atendente',
                'category' => 'Acesso',
                'subject' => 'Seus acessos ao portal de atendimento',
                'body' => "<h1>Bem-vindo ao portal</h1>\n<p>Ola, {{user_name}}.</p>\n<p>Seu acesso ao portal foi criado.</p>\n<p><strong>E-mail:</strong> {{user_email}}</p>\n<p>Defina sua senha pelo link: <a href=\"{{setup_url}}\">{{setup_url}}</a></p>",
            ],
            'email.brevo_test' => [
                'channel' => MessageTemplate::CHANNEL_EMAIL,
                'name' => 'Teste de e-mail',
                'category' => 'Sistema',
                'subject' => 'Teste de email da instancia {{instance_name}}',
                'body' => "<h1>Teste de e-mail</h1>\n<p>Este e um teste da configuracao de e-mail da instancia <strong>{{instance_name}}</strong>.</p>\n<p>Se voce recebeu esta mensagem, o envio esta funcional.</p>",
            ],
            'email.department_internal' => [
                'channel' => MessageTemplate::CHANNEL_EMAIL,
                'name' => 'Solicitacao interna para departamento',
                'category' => 'Solicitacoes internas',
                'subject' => '{{headline}}',
                'body' => "<h1>{{headline}}</h1>\n<p><strong>Departamento:</strong> {{department_name}}</p>\n<p><strong>Solicitante:</strong> {{actor_name}}</p>\n<p><strong>Resumo:</strong> {{summary}}</p>\n<p>{{reason_line}}</p>\n<p><a href=\"{{portal_url}}\">Abrir atendimento</a></p>",
            ],
            'whatsapp.transfer_department' => [
                'channel' => MessageTemplate::CHANNEL_WHATSAPP,
                'name' => 'WhatsApp - transferencia para departamento',
                'category' => 'Transferencias',
                'subject' => null,
                'body' => "Atendimento encaminhado para {{department_name}}.\nCliente: {{contact_name}}\nTelefone: {{contact_phone}}\nEncaminhado por: {{actor_name}}\nMotivo: {{reason}}\nUltima mensagem: \"{{last_inbound_message}}\"\nAbrir atendimento: {{portal_url}}",
            ],
            'whatsapp.transfer_user' => [
                'channel' => MessageTemplate::CHANNEL_WHATSAPP,
                'name' => 'WhatsApp - transferencia para atendente',
                'category' => 'Transferencias',
                'subject' => null,
                'body' => "Atendimento transferido para {{target_user_name}}.\nCliente: {{contact_name}}\nTelefone: {{contact_phone}}\nDepartamento: {{department_name}}\nEncaminhado por: {{actor_name}}\nMotivo: {{reason}}\nUltima mensagem: \"{{last_inbound_message}}\"\nAbrir atendimento: {{portal_url}}",
            ],
        ];
    }

    public function renderSystem(
        int $organizationId,
        string $systemKey,
        string $channel,
        ?Conversation $conversation,
        ?User $user,
        array $context = [],
    ): array {
        $fallback = self::systemTemplateCatalog()[$systemKey] ?? [
            'name' => $systemKey,
            'subject' => null,
            'body' => '',
        ];

        $template = MessageTemplate::query()
            ->where('organization_id', $organizationId)
            ->where('channel', $channel)
            ->where('system_key', $systemKey)
            ->where('is_active', true)
            ->first();

        $subject = $template?->subject ?? ($fallback['subject'] ?? null);
        $body = $template?->body ?? ($fallback['body'] ?? '');

        return [
            'template' => $template,
            'system_key' => $systemKey,
            'subject' => $subject ? $this->renderText((string) $subject, $conversation, $user, $context) : null,
            'body' => $this->renderText((string) $body, $conversation, $user, $context),
        ];
    }

    public function renderText(string $text, ?Conversation $conversation = null, ?User $user = null, array $context = []): string
    {
        if ($conversation) {
            $text = $this->messageVariableService->render($text, $conversation, $user, $context);
        }

        $replacements = collect($context)
            ->mapWithKeys(function (mixed $value, string $key) {
                $value = $value instanceof HtmlString ? $value->toHtml() : (string) $value;

                return [
                    '{{' . $key . '}}' => $value,
                    '{' . $key . '}' => $value,
                ];
            })
            ->all();

        return strtr($text, $replacements);
    }

    public function renderForMailable(int $organizationId, Mailable $mailable, ?string $recipient = null): array
    {
        $systemKey = $this->systemKeyForMailable($mailable);
        $context = $this->contextForMailable($mailable);

        if (! $systemKey) {
            $html = $mailable->render();

            return [
                'template' => null,
                'system_key' => null,
                'subject' => $mailable->subject ?: 'Mensagem do portal',
                'body' => $html,
            ];
        }

        $rendered = $this->renderSystem(
            organizationId: $organizationId,
            systemKey: $systemKey,
            channel: MessageTemplate::CHANNEL_EMAIL,
            conversation: $context['conversation'] ?? null,
            user: $context['user'] ?? null,
            context: $context + ['recipient' => $recipient ?? '']
        );

        if (blank($rendered['body'] ?? null)) {
            $rendered['body'] = $mailable->render();
        }

        $rendered['subject'] = $rendered['subject'] ?: ($mailable->subject ?: 'Mensagem do portal');

        return $rendered;
    }

    public function recordUsage(
        ?MessageTemplate $template,
        int $organizationId,
        string $channel,
        ?string $purpose = null,
        ?string $recipient = null,
        ?Conversation $conversation = null,
        mixed $conversationMessage = null,
        ?User $user = null,
        string $status = 'sent',
        array $metadata = [],
    ): void {
        MessageTemplateUsage::query()->create([
            'organization_id' => $organizationId,
            'message_template_id' => $template?->id,
            'conversation_id' => $conversation?->id,
            'conversation_message_id' => $conversationMessage?->id,
            'user_id' => $user?->id,
            'channel' => $channel,
            'purpose' => $purpose,
            'recipient' => $this->maskRecipient($recipient),
            'status' => $status,
            'metadata' => $metadata,
        ]);
    }

    private function systemKeyForMailable(Mailable $mailable): ?string
    {
        return match (true) {
            $mailable instanceof PasswordResetMail => 'email.password_reset',
            $mailable instanceof AttendantWelcomeMail => 'email.attendant_welcome',
            $mailable instanceof BrevoTestMail => 'email.brevo_test',
            $mailable instanceof DepartmentInternalConversationMail => 'email.department_internal',
            default => null,
        };
    }

    private function contextForMailable(Mailable $mailable): array
    {
        if ($mailable instanceof PasswordResetMail) {
            return [
                'user' => $mailable->user,
                'user_name' => $mailable->user->name,
                'user_email' => $mailable->user->email,
                'reset_url' => $mailable->resetUrl,
            ];
        }

        if ($mailable instanceof AttendantWelcomeMail) {
            return [
                'user' => $mailable->user,
                'user_name' => $mailable->user->name,
                'user_email' => $mailable->user->email,
                'setup_url' => $mailable->setupUrl,
            ];
        }

        if ($mailable instanceof BrevoTestMail) {
            return [
                'instance_name' => $mailable->instance->name,
                'organization_name' => $mailable->instance->organization?->name ?? '',
            ];
        }

        if ($mailable instanceof DepartmentInternalConversationMail) {
            return [
                'conversation' => $mailable->conversation,
                'department_name' => $mailable->department->name,
                'headline' => $mailable->headline,
                'summary' => $mailable->summary,
                'actor_name' => $mailable->actor?->name ?? 'Sistema',
                'reason' => $mailable->reason ?? '',
                'reason_line' => filled($mailable->reason) ? 'Motivo: ' . $mailable->reason : '',
                'portal_url' => $mailable->portalUrl,
            ];
        }

        return [];
    }

    private function maskRecipient(?string $recipient): ?string
    {
        if (blank($recipient)) {
            return null;
        }

        if (str_contains((string) $recipient, '@')) {
            return '***@' . Str::of((string) $recipient)->after('@')->toString();
        }

        return Str::of((string) $recipient)->replaceMatches('/\d(?=\d{4})/', '*')->toString();
    }
}
