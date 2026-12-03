<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\WhatsappInstance;

class AutomationSettingsService
{
    public const DEFAULT_AUTO_REPLY_ENABLED = true;

    public const DEFAULT_AUTO_REPLY_MESSAGE = "👋 *Olá, {contact_name}!*\n\nRecebemos sua mensagem para *{department}*. Em breve, um atendente da *{organization_name}* irá responder.";

    public const DEFAULT_AUTO_REPLY_COOLDOWN_MINUTES = 360;

    public const DEFAULT_CLOSING_MESSAGE_ENABLED = true;

    public const DEFAULT_CLOSING_MESSAGE = "✅ *Atendimento encerrado*\n\nSe precisar de algo mais, envie uma nova mensagem.";

    public const DEFAULT_REOPEN_DEPARTMENT_MENU_ENABLED = true;

    public const DEFAULT_REOPEN_DEPARTMENT_MENU_INTRO = 'Olá! Para iniciar um novo atendimento, escolha uma das opções abaixo.';

    public const DEFAULT_REOPEN_DEPARTMENT_CONFIRMATION_MESSAGE = "✅ *Atendimento direcionado*\n\nVocê foi encaminhado para *{department}*. Em breve, um atendente irá responder.";

    public const DEFAULT_KEYWORD_ROUTING_ENABLED = false;

    public const DEFAULT_KEYWORD_ROUTING_RULES = '';

    public const DEFAULT_INTERNAL_SERVICE_ENABLED = false;

    public const DEFAULT_INTERNAL_SERVICE_AUDIENCE_PROMPT = "🔎 *Identificação do atendimento*\n\nAntes de continuar, escolha uma opção:\n\n*1.* Atendimento interno\n*2.* Atendimento externo";

    public const DEFAULT_INTERNAL_SERVICE_REGISTRATION_PROMPT = 'Perfeito. Informe sua matrícula ou código interno para continuar.';

    public const DEFAULT_INTERNAL_SERVICE_INVALID_REGISTRATION_MESSAGE = 'Não localizei esse cadastro interno. Confira a matrícula e envie novamente, ou responda 0 para seguir como atendimento externo.';

    public const DEFAULT_INTERNAL_SERVICE_MENU_INTRO = 'Atendimento interno identificado. Escolha o departamento desejado:';

    public const DEFAULT_INTERNAL_SERVICE_CONFIRMATION_MESSAGE = 'Atendimento interno direcionado para {department}. Em breve o setor responsável fará o retorno.';

    public const DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_ENABLED = false;

    public const DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE = 'Seu atendimento foi encaminhado para {department}. Em breve o novo setor dara continuidade.';

    public const DEFAULT_AI_SUMMARY_ENABLED = false;

    public const DEFAULT_AI_SUMMARY_TRIGGER = 'on_transfer';

    public const DEFAULT_AI_SUMMARY_MODEL = 'gpt-5-nano';

    public const DEFAULT_SEND_TIMEOUT_SECONDS = 20;

    public const DEFAULT_CUSTOM_MESSAGE_VARIABLES = MessageVariableService::DEFAULT_CUSTOM_VARIABLES;

    public const DEFAULT_TEMPLATE_PROFILE = 'generic';

    public function __construct(
        private readonly MessageVariableService $messageVariableService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function defaultSettings(): array
    {
        return [
            'auto_reply_enabled' => self::DEFAULT_AUTO_REPLY_ENABLED,
            'reduce_redundant_reception_messages' => false,
            'auto_reply_message' => self::DEFAULT_AUTO_REPLY_MESSAGE,
            'auto_reply_cooldown_minutes' => self::DEFAULT_AUTO_REPLY_COOLDOWN_MINUTES,
            'closing_message_enabled' => self::DEFAULT_CLOSING_MESSAGE_ENABLED,
            'closing_message' => self::DEFAULT_CLOSING_MESSAGE,
            'reopen_department_menu_enabled' => self::DEFAULT_REOPEN_DEPARTMENT_MENU_ENABLED,
            'reopen_department_menu_intro' => self::DEFAULT_REOPEN_DEPARTMENT_MENU_INTRO,
            'reopen_department_confirmation_message' => self::DEFAULT_REOPEN_DEPARTMENT_CONFIRMATION_MESSAGE,
            'keyword_routing_enabled' => self::DEFAULT_KEYWORD_ROUTING_ENABLED,
            'keyword_routing_rules' => self::DEFAULT_KEYWORD_ROUTING_RULES,
            'internal_service_enabled' => self::DEFAULT_INTERNAL_SERVICE_ENABLED,
            'internal_service_audience_prompt' => self::DEFAULT_INTERNAL_SERVICE_AUDIENCE_PROMPT,
            'internal_service_registration_prompt' => self::DEFAULT_INTERNAL_SERVICE_REGISTRATION_PROMPT,
            'internal_service_invalid_registration_message' => self::DEFAULT_INTERNAL_SERVICE_INVALID_REGISTRATION_MESSAGE,
            'internal_service_menu_intro' => self::DEFAULT_INTERNAL_SERVICE_MENU_INTRO,
            'internal_service_confirmation_message' => self::DEFAULT_INTERNAL_SERVICE_CONFIRMATION_MESSAGE,
            'customer_department_transfer_notification_enabled' => self::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_ENABLED,
            'customer_department_transfer_notification_message' => self::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE,
            'ai_summary_enabled' => self::DEFAULT_AI_SUMMARY_ENABLED,
            'ai_summary_trigger' => self::DEFAULT_AI_SUMMARY_TRIGGER,
            'ai_summary_model' => self::DEFAULT_AI_SUMMARY_MODEL,
            'send_timeout_seconds' => self::DEFAULT_SEND_TIMEOUT_SECONDS,
            'custom_message_variables' => self::DEFAULT_CUSTOM_MESSAGE_VARIABLES,
            'message_template_profile' => self::DEFAULT_TEMPLATE_PROFILE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(?WhatsappInstance $instance): array
    {
        $settings = array_merge(self::defaultSettings(), $instance?->settings ?? []);

        $settings['reduce_redundant_reception_messages'] = filter_var($settings['reduce_redundant_reception_messages'], FILTER_VALIDATE_BOOL);
        $settings['auto_reply_enabled'] = filter_var($settings['auto_reply_enabled'], FILTER_VALIDATE_BOOL);
        $settings['auto_reply_message'] = $this->normalizeMessage(
            $settings['auto_reply_message'] ?? null,
            self::DEFAULT_AUTO_REPLY_MESSAGE
        );
        $settings['auto_reply_cooldown_minutes'] = max(0, (int) ($settings['auto_reply_cooldown_minutes'] ?? self::DEFAULT_AUTO_REPLY_COOLDOWN_MINUTES));
        $settings['closing_message_enabled'] = filter_var($settings['closing_message_enabled'], FILTER_VALIDATE_BOOL);
        $settings['closing_message'] = $this->normalizeMessage(
            $settings['closing_message'] ?? null,
            self::DEFAULT_CLOSING_MESSAGE
        );
        $settings['reopen_department_menu_enabled'] = filter_var($settings['reopen_department_menu_enabled'], FILTER_VALIDATE_BOOL);
        $settings['reopen_department_menu_intro'] = $this->normalizeMessage(
            $settings['reopen_department_menu_intro'] ?? null,
            self::DEFAULT_REOPEN_DEPARTMENT_MENU_INTRO
        );
        $settings['reopen_department_confirmation_message'] = $this->normalizeMessage(
            $settings['reopen_department_confirmation_message'] ?? null,
            self::DEFAULT_REOPEN_DEPARTMENT_CONFIRMATION_MESSAGE
        );
        $settings['keyword_routing_enabled'] = filter_var($settings['keyword_routing_enabled'], FILTER_VALIDATE_BOOL);
        $settings['keyword_routing_rules'] = trim((string) ($settings['keyword_routing_rules'] ?? ''));
        $settings['internal_service_enabled'] = filter_var($settings['internal_service_enabled'], FILTER_VALIDATE_BOOL);
        $settings['internal_service_audience_prompt'] = $this->normalizeMessage(
            $settings['internal_service_audience_prompt'] ?? null,
            self::DEFAULT_INTERNAL_SERVICE_AUDIENCE_PROMPT
        );
        $settings['internal_service_registration_prompt'] = $this->normalizeMessage(
            $settings['internal_service_registration_prompt'] ?? null,
            self::DEFAULT_INTERNAL_SERVICE_REGISTRATION_PROMPT
        );
        $settings['internal_service_invalid_registration_message'] = $this->normalizeMessage(
            $settings['internal_service_invalid_registration_message'] ?? null,
            self::DEFAULT_INTERNAL_SERVICE_INVALID_REGISTRATION_MESSAGE
        );
        $settings['internal_service_menu_intro'] = $this->normalizeMessage(
            $settings['internal_service_menu_intro'] ?? null,
            self::DEFAULT_INTERNAL_SERVICE_MENU_INTRO
        );
        $settings['internal_service_confirmation_message'] = $this->normalizeMessage(
            $settings['internal_service_confirmation_message'] ?? null,
            self::DEFAULT_INTERNAL_SERVICE_CONFIRMATION_MESSAGE
        );
        $settings['customer_department_transfer_notification_enabled'] = filter_var($settings['customer_department_transfer_notification_enabled'], FILTER_VALIDATE_BOOL);
        $settings['customer_department_transfer_notification_message'] = $this->normalizeMessage(
            $settings['customer_department_transfer_notification_message'] ?? null,
            self::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE
        );
        $settings['ai_summary_enabled'] = filter_var($settings['ai_summary_enabled'], FILTER_VALIDATE_BOOL);
        $settings['ai_summary_trigger'] = $this->normalizeAiSummaryTrigger((string) ($settings['ai_summary_trigger'] ?? self::DEFAULT_AI_SUMMARY_TRIGGER));
        $settings['ai_summary_model'] = $this->normalizeAiSummaryModel((string) ($settings['ai_summary_model'] ?? self::DEFAULT_AI_SUMMARY_MODEL));
        $settings['send_timeout_seconds'] = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? self::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $settings['custom_message_variables'] = trim((string) ($settings['custom_message_variables'] ?? ''));
        $settings['message_template_profile'] = $this->normalizeTemplateProfile((string) ($settings['message_template_profile'] ?? self::DEFAULT_TEMPLATE_PROFILE));

        return $settings;
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function templateProfiles(): array
    {
        return [
            'generic' => [
                'label' => 'Atendimento Geral',
                'auto_reply_message' => 'Olá {contact_name}! Recebemos sua mensagem para {department}. Em breve um atendente da {organization_name} irá te responder.',
                'closing_message' => 'Atendimento encerrado. Se precisar de algo mais, envie uma nova mensagem.',
                'reopen_department_menu_intro' => 'Olá! Para iniciar um novo atendimento, escolha o departamento desejado:',
                'reopen_department_confirmation_message' => 'Atendimento direcionado para {department}. Em breve um atendente irá te responder.',
            ],
            'school' => [
                'label' => 'Escola / Instituição de Ensino',
                'auto_reply_message' => 'Olá {contact_name}! Recebemos sua mensagem para {department}. Em breve um atendente da {organization_name} irá te responder.',
                'closing_message' => 'Atendimento encerrado. Se precisar de algo mais, envie uma nova mensagem.',
                'reopen_department_menu_intro' => 'Olá! Para iniciar um novo atendimento, escolha o setor desejado:',
                'reopen_department_confirmation_message' => 'Atendimento direcionado para {department}. Em breve um atendente da instituição irá te responder.',
            ],
            'clinic' => [
                'label' => 'Clínica / Saúde',
                'auto_reply_message' => 'Olá! Recebemos sua mensagem para {department}. Em breve nossa equipe irá te responder.',
                'closing_message' => 'Atendimento encerrado. Se precisar de algo mais, envie uma nova mensagem.',
                'reopen_department_menu_intro' => 'Olá! Para iniciar um novo atendimento, escolha a área desejada:',
                'reopen_department_confirmation_message' => 'Atendimento direcionado para {department}. Em breve nossa equipe irá te responder.',
            ],
        ];
    }

    public function renderTemplate(string $template, Conversation $conversation, array $extra = []): string
    {
        $conversation->loadMissing(['contact', 'currentDepartment', 'organization']);

        return $this->messageVariableService->render($template, $conversation, null, array_merge([
            'department' => $conversation->currentDepartment?->name ?? 'nosso time',
            'contact_name' => $conversation->contact?->name ?? 'você',
            'organization_name' => $conversation->organization?->name ?? 'nossa organização',
            'school_name' => $conversation->organization?->name ?? 'nossa organização',
            'phone' => $conversation->contact?->phone ?? '',
        ], $extra));
    }

    private function normalizeMessage(mixed $value, string $fallback): string
    {
        return filled($value)
            ? trim((string) $value)
            : $fallback;
    }

    private function normalizeTemplateProfile(string $value): string
    {
        return array_key_exists($value, self::templateProfiles())
            ? $value
            : self::DEFAULT_TEMPLATE_PROFILE;
    }

    private function normalizeAiSummaryTrigger(string $value): string
    {
        return in_array($value, ['on_transfer', 'disabled'], true)
            ? $value
            : self::DEFAULT_AI_SUMMARY_TRIGGER;
    }

    private function normalizeAiSummaryModel(string $value): string
    {
        return array_key_exists($value, $this->aiSummaryModels())
            ? $value
            : self::DEFAULT_AI_SUMMARY_MODEL;
    }

    /**
     * @return array<string, string>
     */
    public static function aiSummaryModels(): array
    {
        return [
            'gpt-5-nano' => 'gpt-5-nano',
            'gpt-5-mini' => 'gpt-5-mini',
            'gpt-4o-mini' => 'gpt-4o-mini',
            'gpt-4.1-mini' => 'gpt-4.1-mini',
        ];
    }
}
