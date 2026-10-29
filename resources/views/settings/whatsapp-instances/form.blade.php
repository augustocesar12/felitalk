@extends('layouts.painel')
@section('title', $isEdit ? 'Preferências do WhatsApp' : 'Configuração técnica do WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Preferências do WhatsApp' : 'Configuração técnica do WhatsApp' }}</h1>
        <p>{{ $isEdit ? 'Ajuste o nome e o comportamento das mensagens automáticas.' : 'Área avançada para uso da equipe de suporte ou integrações especiais.' }}</p>
    </div>
    <a href="{{ route('settings.whatsapp-instances.index') }}" class="btn-outline-erpro">
        <i class="bi bi-arrow-left"></i> Voltar
    </a>
</div>

<div class="erpro-card">
    <form method="POST" action="{{ $isEdit ? route('settings.whatsapp-instances.update', $instance) : route('settings.whatsapp-instances.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        @php
            $automationSettings = array_merge(
                \App\Services\WhatsApp\AutomationSettingsService::defaultSettings(),
                $instance->settings ?? []
            );
            $aiSettings = $aiSettings ?? [
                'credential_source' => 'environment',
                'base_url' => config('services.openai.base_url', 'https://api.openai.com/v1'),
                'ready' => filled(config('services.openai.api_key')),
            ];
            $templateProfiles = \App\Services\WhatsApp\AutomationSettingsService::templateProfiles();
            $aiSummaryModels = \App\Services\WhatsApp\AutomationSettingsService::aiSummaryModels();
            $defaultBrevoHost = config('services.brevo.smtp_host');
            $defaultBrevoPort = config('services.brevo.smtp_port');
            $defaultBrevoScheme = config('services.brevo.smtp_scheme');
            $defaultBrevoApiUrl = config('services.brevo.api_url');
            $isMetaManaged = $instance->isMetaManagedCloudApi();
            $showTechnical = ! $isEdit || request()->boolean('advanced');
        @endphp

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro" for="whatsappInstanceName">Nome deste canal</label>
                <input type="text" id="whatsappInstanceName" name="name" class="form-control-erpro" maxlength="255" value="{{ old('name', $instance->name) }}" required>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">Exemplo: Atendimento principal ou Secretaria.</div>
            </div>
            @if($isEdit && ! $isMetaManaged && ! $showTechnical)
                <div class="col-md-6" style="display:flex;align-items:end;">
                    <a href="{{ route('settings.whatsapp-instances.edit', ['instance' => $instance, 'advanced' => 1]) }}" class="btn-outline-erpro"><i class="bi bi-lock"></i> Configuração técnica</a>
                </div>
            @endif
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Provider</label>
                @if($isMetaManaged)
                    <input type="hidden" name="provider" value="whatsapp_cloud_api">
                @endif
                <select name="provider" class="form-control-erpro" required @disabled($isMetaManaged)>
                    @foreach(['evolution_go' => 'Evolution Go', 'evolution_api' => 'Evolution API', 'whatsapp_cloud_api' => 'WhatsApp Cloud API'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('provider', $instance->provider) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Instance key</label>
                <input type="text" name="instance_key" class="form-control-erpro" value="{{ old('instance_key', $instance->instance_key) }}" required>
            </div>
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Base URL</label>
                <input type="url" name="base_url" class="form-control-erpro" value="{{ old('base_url', $instance->base_url) }}" placeholder="https://evolution.seudominio.com" required>
            </div>
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">API key</label>
                <input type="password" name="api_key" class="form-control-erpro" value="" autocomplete="new-password" @required(! $isEdit)>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    {{ $isEdit ? 'Deixe em branco para manter a chave atual.' : 'A chave sera salva criptografada.' }}
                </div>
            </div>
            @if($isMetaManaged)
            <div class="col-12">
                <div style="padding:14px 16px;border:1px solid #bbf7d0;border-radius:14px;background:#f0fdf4;">
                    <div style="font-weight:700;color:#14532d;margin-bottom:4px;">Conexão gerenciada pela Meta</div>
                    <div style="font-size:12px;color:#166534;line-height:1.6;">
                        Número {{ $instance->phone_number ?: 'conectado' }} · WABA final {{ substr((string) ($instance->settings['cloud_api_business_account_id'] ?? ''), -4) }}.
                        Tokens, assinatura, PIN e identificadores são protegidos pela plataforma e não podem ser editados nesta tela.
                    </div>
                </div>
            </div>
            @else
            <div class="col-12" @if(! $showTechnical) hidden @endif>
                <div style="padding:14px 16px;border:1px solid #dbeafe;border-radius:14px;background:#f8fbff;">
                    <div style="font-weight:700;color:#0f172a;margin-bottom:4px;">WhatsApp Cloud API</div>
                    <div style="font-size:12px;color:#475569;line-height:1.6;">
                        Use os campos abaixo quando o provider for <code>whatsapp_cloud_api</code>. Para Evolution, eles podem ficar em branco.
                    </div>
                </div>
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API access token</label>
                <input type="password" name="cloud_api_access_token" class="form-control-erpro" value="" autocomplete="new-password">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    {{ $isEdit ? 'Opcional. Deixe em branco para manter o token atual salvo nesta instancia.' : 'Obrigatorio para provider WhatsApp Cloud API.' }}
                </div>
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API phone number ID</label>
                <input type="text" name="cloud_api_phone_number_id" class="form-control-erpro" value="{{ old('cloud_api_phone_number_id', $instance->settings['cloud_api_phone_number_id'] ?? '') }}" placeholder="123456789012345">
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API business account ID</label>
                <input type="text" name="cloud_api_business_account_id" class="form-control-erpro" value="{{ old('cloud_api_business_account_id', $instance->settings['cloud_api_business_account_id'] ?? '') }}" placeholder="109876543210987">
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API verify token</label>
                <input type="text" name="cloud_api_verify_token" class="form-control-erpro" value="{{ old('cloud_api_verify_token', $instance->settings['cloud_api_verify_token'] ?? '') }}" placeholder="token-de-verificacao">
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API app secret</label>
                <input type="password" name="cloud_api_app_secret" class="form-control-erpro" value="" autocomplete="new-password">
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    {{ $isEdit ? 'Obrigatorio se a instancia ainda nao tiver app secret salvo. Deixe em branco para manter o atual.' : 'Obrigatorio para validar a assinatura do webhook da Cloud API.' }}
                </div>
            </div>
            <div class="col-md-3" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API version</label>
                <input type="text" name="cloud_api_version" class="form-control-erpro" value="{{ old('cloud_api_version', $instance->settings['cloud_api_version'] ?? 'v23.0') }}" placeholder="v23.0">
            </div>
            <div class="col-md-9" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Cloud API webhook URL</label>
                <input type="url" name="cloud_api_webhook_url" class="form-control-erpro" value="{{ old('cloud_api_webhook_url', $instance->settings['cloud_api_webhook_url'] ?? route('webhooks.whatsapp-cloud-api')) }}" placeholder="{{ route('webhooks.whatsapp-cloud-api') }}">
            </div>
            @endif
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Telefone</label>
                <input type="text" name="phone_number" class="form-control-erpro" value="{{ old('phone_number', $instance->phone_number) }}" placeholder="5511999999999">
            </div>
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Status</label>
                <select name="status" class="form-control-erpro" required>
                    @foreach(['pending' => 'Pendente', 'connected' => 'Conectada', 'disconnected' => 'Desconectada', 'error' => 'Erro'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('status', $instance->status) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6" @if($isMetaManaged || ! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Ativa</label>
                <select name="is_active" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_active', (int) $instance->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $instance->is_active) === '0')>Não</option>
                </select>
            </div>
            <div class="col-md-6" @if(! $showTechnical) hidden @endif>
                <label class="form-label-erpro">Timeout de envio ao WhatsApp</label>
                <input type="number" min="5" max="120" name="send_timeout_seconds" class="form-control-erpro" value="{{ old('send_timeout_seconds', $automationSettings['send_timeout_seconds']) }}" required>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Em segundos. Ajuste somente se o serviço de mensagens estiver respondendo lentamente.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <ul class="nav nav-tabs" id="instanceConfigTabs" role="tablist" style="border-bottom:1px solid #dbe3f0;">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="automations-tab" data-bs-toggle="tab" data-bs-target="#automations-pane" type="button" role="tab" aria-controls="automations-pane" aria-selected="true">
                            Automações
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="variables-tab" data-bs-toggle="tab" data-bs-target="#variables-pane" type="button" role="tab" aria-controls="variables-pane" aria-selected="false">
                            Variáveis
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="ai-tab" data-bs-toggle="tab" data-bs-target="#ai-pane" type="button" role="tab" aria-controls="ai-pane" aria-selected="false">
                            IA
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="email-tab" data-bs-toggle="tab" data-bs-target="#email-pane" type="button" role="tab" aria-controls="email-pane" aria-selected="false">
                            E-mail
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="instanceConfigTabsContent" style="padding-top:18px;">
                    <div class="tab-pane fade show active" id="automations-pane" role="tabpanel" aria-labelledby="automations-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Mensagens automáticas</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Você pode usar os placeholders <code>{department}</code>, <code>{contact_name}</code> e <code>{organization_name}</code>.
                                </div>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label-erpro">Modelo de mensagens</label>
                                <select name="message_template_profile" id="messageTemplateProfile" class="form-control-erpro">
                                    @foreach($templateProfiles as $profileKey => $profile)
                                        <option value="{{ $profileKey }}" @selected(old('message_template_profile', $automationSettings['message_template_profile']) === $profileKey)>{{ $profile['label'] }}</option>
                                    @endforeach
                                </select>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Escolha um modelo base e aplique os textos prontos. Depois você pode personalizar livremente.
                                </div>
                            </div>
                            <div class="col-md-4" style="display:flex;align-items:end;">
                                <button type="button" id="applyMessageTemplateButton" class="btn-outline-erpro" style="width:100%;">
                                    Aplicar modelo
                                </button>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Saudação inicial</label>
                                <select name="auto_reply_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('auto_reply_enabled', (int) $automationSettings['auto_reply_enabled']) === '1')>Ativada</option>
                                    <option value="0" @selected((string) old('auto_reply_enabled', (int) $automationSettings['auto_reply_enabled']) === '0')>Desativada</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Intervalo mínimo entre respostas</label>
                                <input type="number" min="0" max="10080" name="auto_reply_cooldown_minutes" class="form-control-erpro" value="{{ old('auto_reply_cooldown_minutes', $automationSettings['auto_reply_cooldown_minutes']) }}" required>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Em minutos. Use 360 para limitar a uma saudação a cada 6 horas.
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem inicial</label>
                                <textarea id="autoReplyMessageField" name="auto_reply_message" rows="3" class="form-control-erpro" maxlength="2000">{{ old('auto_reply_message', $automationSettings['auto_reply_message']) }}</textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro" for="reduceRedundantReception">Reduzir mensagens de recepção redundantes</label>
                                <select id="reduceRedundantReception" name="reduce_redundant_reception_messages" class="form-control-erpro">
                                    <option value="0" @selected((string) old('reduce_redundant_reception_messages', (int) $automationSettings['reduce_redundant_reception_messages']) === '0')>Desativado</option>
                                    <option value="1" @selected((string) old('reduce_redundant_reception_messages', (int) $automationSettings['reduce_redundant_reception_messages']) === '1')>Ativado</option>
                                </select>
                                <small>Evita a confirmação padrão quando já há mensagem inicial do setor ou menu comercial, e uma nova saudação após a escolha do departamento. Textos personalizados e avisos de pagamento ou chamado são preservados.</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Mensagem de encerramento</label>
                                <select name="closing_message_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('closing_message_enabled', (int) $automationSettings['closing_message_enabled']) === '1')>Ativada</option>
                                    <option value="0" @selected((string) old('closing_message_enabled', (int) $automationSettings['closing_message_enabled']) === '0')>Desativada</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Texto de encerramento</label>
                                <textarea id="closingMessageField" name="closing_message" rows="2" class="form-control-erpro" maxlength="2000">{{ old('closing_message', $automationSettings['closing_message']) }}</textarea>
                            </div>

                            <div class="col-12">
                                <hr style="margin:8px 0 2px;">
                            </div>

                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Atendimento interno</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Use esse módulo para identificar professores e colaboradores antes de levar o atendimento para setores internos como RH, TI ou coordenações.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Módulo de atendimento interno</label>
                                <select name="internal_service_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('internal_service_enabled', (int) ($automationSettings['internal_service_enabled'] ?? false)) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('internal_service_enabled', (int) ($automationSettings['internal_service_enabled'] ?? false)) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Mensagem para solicitar matrícula</label>
                                <textarea name="internal_service_registration_prompt" rows="3" class="form-control-erpro" maxlength="2000">{{ old('internal_service_registration_prompt', $automationSettings['internal_service_registration_prompt'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_REGISTRATION_PROMPT) }}</textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Mensagem de matrícula inválida</label>
                                <textarea name="internal_service_invalid_registration_message" rows="3" class="form-control-erpro" maxlength="2000">{{ old('internal_service_invalid_registration_message', $automationSettings['internal_service_invalid_registration_message'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_INVALID_REGISTRATION_MESSAGE) }}</textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Introdução do menu interno</label>
                                <textarea name="internal_service_menu_intro" rows="2" class="form-control-erpro" maxlength="2000">{{ old('internal_service_menu_intro', $automationSettings['internal_service_menu_intro'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_MENU_INTRO) }}</textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem de confirmação do setor interno</label>
                                <textarea name="internal_service_confirmation_message" rows="2" class="form-control-erpro" maxlength="2000">{{ old('internal_service_confirmation_message', $automationSettings['internal_service_confirmation_message'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_CONFIRMATION_MESSAGE) }}</textarea>
                            </div>

                            <div class="col-12">
                                <hr style="margin:8px 0 2px;">
                            </div>

                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Transferencias</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Avise o cliente automaticamente quando o atendimento for encaminhado para outro departamento.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Avisar cliente na transferencia de departamento</label>
                                <select name="customer_department_transfer_notification_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('customer_department_transfer_notification_enabled', (int) ($automationSettings['customer_department_transfer_notification_enabled'] ?? false)) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('customer_department_transfer_notification_enabled', (int) ($automationSettings['customer_department_transfer_notification_enabled'] ?? false)) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem para o cliente</label>
                                <textarea name="customer_department_transfer_notification_message" rows="2" class="form-control-erpro" maxlength="2000">{{ old('customer_department_transfer_notification_message', $automationSettings['customer_department_transfer_notification_message'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE) }}</textarea>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Use <code>{department}</code>, <code>{contact_name}</code> e <code>{organization_name}</code>.
                                </div>
                            </div>

                            <div class="col-12">
                                <hr style="margin:8px 0 2px;">
                            </div>

                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Fluxo pós-encerramento</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Quando o cliente voltar a falar depois do encerramento, você pode exibir um menu de departamentos.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Menu de departamentos após encerramento</label>
                                <select name="reopen_department_menu_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('reopen_department_menu_enabled', (int) $automationSettings['reopen_department_menu_enabled']) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('reopen_department_menu_enabled', (int) $automationSettings['reopen_department_menu_enabled']) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Introdução do menu</label>
                                <textarea id="reopenDepartmentMenuIntroField" name="reopen_department_menu_intro" rows="2" class="form-control-erpro" maxlength="2000">{{ old('reopen_department_menu_intro', $automationSettings['reopen_department_menu_intro']) }}</textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem de confirmação do departamento</label>
                                <textarea id="reopenDepartmentConfirmationField" name="reopen_department_confirmation_message" rows="2" class="form-control-erpro" maxlength="2000">{{ old('reopen_department_confirmation_message', $automationSettings['reopen_department_confirmation_message']) }}</textarea>
                            </div>

                            <div class="col-12">
                                <hr style="margin:8px 0 2px;">
                            </div>

                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Encaminhamento automático</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Crie regras por palavra-chave no formato <code>boleto, mensalidade =&gt; Financeiro</code>. Use o nome ou o slug do departamento.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Encaminhamento por palavra-chave</label>
                                <select name="keyword_routing_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('keyword_routing_enabled', (int) $automationSettings['keyword_routing_enabled']) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('keyword_routing_enabled', (int) $automationSettings['keyword_routing_enabled']) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Regras de encaminhamento</label>
                                <textarea name="keyword_routing_rules" rows="6" class="form-control-erpro" maxlength="6000" placeholder="boleto, mensalidade => Financeiro&#10;matrícula, inscrição => Comercial / Matrículas&#10;histórico, declaração => Secretaria">{{ old('keyword_routing_rules', $automationSettings['keyword_routing_rules']) }}</textarea>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade" id="variables-pane" role="tabpanel" aria-labelledby="variables-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Variáveis para respostas</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    No chat, o atendente pode digitar <code>/</code> para abrir o menu de variáveis. Cadastre atalhos fixos como <code>pix</code>, <code>site</code> e <code>portal_cliente</code>.
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Variáveis personalizadas</label>
                                <textarea name="custom_message_variables" rows="10" class="form-control-erpro" maxlength="6000" placeholder="pix = Chave Pix da organização&#10;mensagem_curta = Linha 1\nLinha 2&#10;mensagem_longa = &quot;&quot;&quot;&#10;Linha 1&#10;Linha 2&#10;Linha 3&#10;&quot;&quot;&quot;&#10;portal_cliente = https://portal.exemplo.com">{{ old('custom_message_variables', $automationSettings['custom_message_variables']) }}</textarea>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Use uma variavel por linha no formato <code>alias = valor</code>. Para quebrar linha dentro do valor, use <code>\n</code> ou um bloco multilinha com <code>"""</code>. Voce pode cadastrar como <code>alias</code>, <code>{alias}</code> ou <code>@{{alias}}</code>. Depois ela pode ser usada no chat com <code>/alias</code> e em mensagens/templates como <code>{alias}</code>.
                                </div>
                            </div>
                            <div class="col-12">
                                <div style="padding:14px 16px;border:1px dashed #cbd5e1;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;">
                                    Variáveis dinâmicas já disponíveis no chat: <code>/nome</code>, <code>/primeiro_nome</code>, <code>/telefone</code>, <code>/atendente</code>, <code>/departamento</code>, <code>/organizacao</code>, <code>/site</code>, <code>/documento_organizacao</code>, <code>/telefone_organizacao</code> e <code>/email_organizacao</code>.
                                    Aliases antigos continuam funcionando: <code>/escola</code>, <code>/cnpj</code>, <code>/telefone_escola</code> e <code>/email_escola</code>.
                                </div>
                            </div>
                        </div>
                    </div>


                    <div class="tab-pane fade" id="ai-pane" role="tabpanel" aria-labelledby="ai-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Resumo por IA</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Gera um resumo apenas do atendimento ativo atual e deixa esse contexto pronto para o proximo atendente nas transferencias. A chave da OpenAI continua sendo global no ambiente.
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Resumo automatico</label>
                                <select name="ai_summary_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('ai_summary_enabled', (int) ($automationSettings['ai_summary_enabled'] ?? false)) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('ai_summary_enabled', (int) ($automationSettings['ai_summary_enabled'] ?? false)) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Momento do resumo</label>
                                <select name="ai_summary_trigger" class="form-control-erpro">
                                    <option value="on_transfer" @selected(old('ai_summary_trigger', $automationSettings['ai_summary_trigger'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_AI_SUMMARY_TRIGGER) === 'on_transfer')>Ao transferir atendimento</option>
                                    <option value="disabled" @selected(old('ai_summary_trigger', $automationSettings['ai_summary_trigger'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_AI_SUMMARY_TRIGGER) === 'disabled')>Nao gerar automaticamente</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label-erpro">Modelo da OpenAI</label>
                                <select name="ai_summary_model" class="form-control-erpro">
                                    @foreach($aiSummaryModels as $value => $label)
                                        <option value="{{ $value }}" @selected(old('ai_summary_model', $automationSettings['ai_summary_model'] ?? \App\Services\WhatsApp\AutomationSettingsService::DEFAULT_AI_SUMMARY_MODEL) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">API URL da OpenAI</label>
                                <input type="url" name="ai_base_url" class="form-control-erpro" value="{{ old('ai_base_url', $instance->ai_base_url ?: ($aiSettings['base_url'] ?? config('services.openai.base_url', 'https://api.openai.com/v1'))) }}" placeholder="https://api.openai.com/v1">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Deixe em branco para usar a URL global do ambiente.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Segredo / API key da OpenAI</label>
                                <input type="password" name="ai_api_key" class="form-control-erpro" value="" autocomplete="new-password">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    {{ $isEdit ? 'Deixe em branco para manter a chave atual da instancia ou continuar usando o .env.' : 'Opcional. Se nao informar, a instancia usara a chave global do ambiente.' }}
                                </div>
                            </div>
                            <div class="col-12">
                                <div style="padding:14px 16px;border:1px dashed #cbd5e1;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;">
                                    O resumo considera somente o atendimento ativo atual. Recomendacao atual: <code>gpt-5-nano</code> para menor custo. O consumo e o custo estimado ficam registrados nos relatorios.
                                </div>
                            </div>
                            <div class="col-12">
                                <div id="aiSummaryStatusCard" style="padding:14px 16px;border:1px solid #dbe3f0;border-radius:14px;background:#f8fafc;">
                                    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                                        <div id="aiCredentialSourceField" style="font-size:12px;color:#475569;">
                                            <strong>Origem da credencial:</strong>
                                            {{ ($aiSettings['credential_source'] ?? 'environment') === 'instance' ? 'Configurada nesta instancia' : 'Fallback do ambiente (.env)' }}
                                        </div>
                                        <div id="aiSummaryReadyField" style="font-size:12px;color:{{ ($aiSettings['ready'] ?? false) ? '#166534' : '#991b1b' }};">
                                            <strong>Status:</strong>
                                            {{ ($aiSettings['ready'] ?? false) ? 'Pronto para testar' : 'Sem credencial disponivel' }}
                                        </div>
                                    </div>
                                    <div id="aiLastTestWrapper" style="display:{{ !empty($automationSettings['ai_last_test_at']) ? 'block' : 'none' }};">
                                        <div id="aiLastTestField" style="font-size:12px;color:#475569;margin-top:8px;">
                                            <strong>Ultimo teste:</strong>
                                            @if(!empty($automationSettings['ai_last_test_at']))
                                                {{ \Illuminate\Support\Carbon::parse($automationSettings['ai_last_test_at'])->format('d/m/Y H:i') }}
                                                - {{ ($automationSettings['ai_last_test_status'] ?? '') === 'success' ? 'Sucesso' : 'Falha' }}
                                                @if(!empty($automationSettings['ai_last_test_model']))
                                                    - modelo {{ $automationSettings['ai_last_test_model'] }}
                                                @endif
                                            @endif
                                        </div>
                                        <div id="aiLastTestMessageField" style="font-size:12px;color:#64748b;margin-top:4px;display:{{ !empty($automationSettings['ai_last_test_message']) ? 'block' : 'none' }};">
                                            {{ $automationSettings['ai_last_test_message'] ?? '' }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @if($isEdit)
                                <div class="col-12">
                                    <div style="padding:16px 18px;border:1px solid #dbe3f0;border-radius:14px;background:#fff;">
                                        <div style="display:flex;justify-content:space-between;align-items:end;gap:12px;flex-wrap:wrap;">
                                            <div style="flex:1 1 320px;">
                                                <label class="form-label-erpro">Teste da conexao com a OpenAI</label>
                                                <div style="font-size:12px;color:#6b7280;">
                                                    Valida a chave global <code>OPENAI_API_KEY</code> com o modelo configurado nesta instancia. O teste nao resume um atendimento real.
                                                </div>
                                            </div>
                                            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                                                <div id="aiSummaryTestFeedback" style="font-size:12px;color:#64748b;display:none;"></div>
                                                <button
                                                    type="button"
                                                    id="testAiSummaryButton"
                                                    class="btn-outline-erpro"
                                                    data-url="{{ route('settings.whatsapp-instances.test-ai-summary', $instance) }}"
                                                    data-csrf="{{ csrf_token() }}"
                                                >
                                                    <i class="bi bi-cpu"></i> Testar OpenAI
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="tab-pane fade" id="email-pane" role="tabpanel" aria-labelledby="email-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">E-mail (Brevo)</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Configure o envio transacional para notificações internas, criação de acessos e redefinição de senha.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Envio de e-mail</label>
                                <select name="mail_notifications_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('mail_notifications_enabled', (int) $instance->mail_notifications_enabled) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('mail_notifications_enabled', (int) $instance->mail_notifications_enabled) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Método de envio</label>
                                <select name="mail_transport" id="mailTransportField" class="form-control-erpro" data-no-select2="true">
                                    <option value="smtp" @selected(old('mail_transport', $instance->mail_transport ?: 'smtp') === 'smtp')>SMTP do Brevo</option>
                                    <option value="api" @selected(old('mail_transport', $instance->mail_transport ?: 'smtp') === 'api')>API do Brevo</option>
                                </select>
                            </div>
                            <div class="col-12 js-mail-smtp-group">
                                <div style="padding:12px 14px;border:1px dashed #cbd5e1;border-radius:12px;background:#f8fafc;font-size:12px;color:#475569;">
                                    Use esta opção quando quiser enviar pelo relay SMTP do Brevo.
                                </div>
                            </div>
                            <div class="col-md-6 js-mail-smtp-group">
                                <label class="form-label-erpro">Host SMTP</label>
                                <input type="text" name="mail_host" class="form-control-erpro" value="{{ old('mail_host', $instance->mail_host ?: $defaultBrevoHost) }}" placeholder="smtp-relay.brevo.com">
                            </div>
                            <div class="col-md-4 js-mail-smtp-group">
                                <label class="form-label-erpro">Porta</label>
                                <input type="number" name="mail_port" min="1" max="65535" class="form-control-erpro" value="{{ old('mail_port', $instance->mail_port ?: $defaultBrevoPort) }}">
                            </div>
                            <div class="col-md-4 js-mail-smtp-group">
                                <label class="form-label-erpro">Protocolo</label>
                                <select name="mail_scheme" class="form-control-erpro">
                                    @foreach(['smtp' => 'TLS/STARTTLS', 'smtps' => 'SSL / SMTPS'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('mail_scheme', $instance->mail_scheme ?: $defaultBrevoScheme) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4 js-mail-smtp-group">
                                <label class="form-label-erpro">Usuario SMTP</label>
                                <input type="text" name="mail_username" class="form-control-erpro" value="{{ old('mail_username', $instance->mail_username) }}" placeholder="seu-login-smtp">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Remetente</label>
                                <input type="text" name="mail_from_name" class="form-control-erpro" value="{{ old('mail_from_name', $instance->mail_from_name ?: ($instance->organization->name ?? 'Portal')) }}" placeholder="Nome do remetente">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">E-mail remetente</label>
                                <input type="email" name="mail_from_address" class="form-control-erpro" value="{{ old('mail_from_address', $instance->mail_from_address) }}" placeholder="no-reply@suaempresa.com">
                            </div>
                            <div class="col-12 js-mail-smtp-group">
                                <label class="form-label-erpro">Senha SMTP</label>
                                <input type="password" name="mail_password" class="form-control-erpro" value="" autocomplete="new-password">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    {{ $isEdit ? 'Deixe em branco para manter a senha SMTP atual.' : 'A senha sera salva criptografada.' }}
                                </div>
                            </div>
                            <div class="col-12 js-mail-api-block" style="display:none;">
                                <div style="padding:12px 14px;border:1px dashed #bfdbfe;border-radius:12px;background:#eff6ff;font-size:12px;color:#1d4ed8;margin-bottom:12px;">
                                    Use esta opção quando quiser enviar diretamente pelo endpoint HTTP do Brevo.
                                </div>
                                <label class="form-label-erpro">URL da API</label>
                                <input type="url" name="mail_api_url" class="form-control-erpro" value="{{ old('mail_api_url', $instance->mail_api_url ?: $defaultBrevoApiUrl) }}" placeholder="https://api.brevo.com/v3/smtp/email">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Endpoint HTTP usado para o envio transacional por API.
                                </div>
                            </div>
                            <div class="col-12 js-mail-api-block" style="display:none;">
                                <label class="form-label-erpro">API key do Brevo</label>
                                <input type="password" name="mail_api_key" class="form-control-erpro" value="" autocomplete="new-password">
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    {{ $isEdit ? 'Deixe em branco para manter a API key atual.' : 'A chave sera salva criptografada e usada no endpoint transacional do Brevo.' }}
                                </div>
                            </div>

                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
            <a href="{{ route('settings.whatsapp-instances.index') }}" class="btn-outline-erpro">Cancelar</a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-check2"></i> Salvar
            </button>
        </div>
    </form>
</div>

@if($isEdit)
    <div class="erpro-card" style="margin-top:16px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
            <div>
                <h3 style="font-size:16px;margin:0 0 4px;">Teste de envio por e-mail</h3>
                <div style="font-size:12px;color:#6b7280;">Use esse teste depois de salvar as credenciais do Brevo.</div>
            </div>
            <form method="POST" action="{{ route('settings.whatsapp-instances.test-email', $instance) }}" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;min-width:min(100%, 560px);">
                @csrf
                <div style="flex:1 1 320px;">
                    <label class="form-label-erpro">E-mail para teste</label>
                    <input type="email" name="test_email_recipient" class="form-control-erpro" value="{{ old('test_email_recipient', auth()->user()?->email) }}" required>
                </div>
                <button type="submit" class="btn-outline-erpro">
                    <i class="bi bi-envelope-check"></i> Enviar teste
                </button>
            </form>
        </div>
    </div>

    <div class="erpro-card" style="margin-top:16px;">
        <div style="display:flex;flex-direction:column;gap:18px;">
            <div>
                <h3 style="font-size:16px;margin:0 0 4px;">Teste de notificacoes</h3>
                <div style="font-size:12px;color:#6b7280;">Valide o aviso interno do portal e a mensagem de transferencia enviada ao cliente.</div>
            </div>

            <form id="portalNotificationTestForm" method="POST" action="{{ route('settings.whatsapp-instances.test-portal-notification', $instance) }}" style="display:flex;justify-content:space-between;align-items:end;gap:12px;flex-wrap:wrap;">
                @csrf
                <div style="flex:1 1 320px;">
                    <label class="form-label-erpro">Notificacao interna do portal</label>
                    <div style="font-size:12px;color:#6b7280;">Use o teste local para validar o popup nativo sem recarregar a tela. Depois, se quiser, envie tambem um aviso real para o seu usuario no portal.</div>
                    <div id="browserNotificationDiagnostics" style="margin-top:10px;padding:12px 14px;border:1px solid #dbe3f0;border-radius:12px;background:#f8fafc;">
                        <div style="font-size:12px;font-weight:700;color:#334155;">Diagnostico do navegador</div>
                        <div id="browserNotificationDiagnosticsStatus" style="font-size:13px;color:#0f172a;margin-top:6px;">Verificando configuracao do navegador...</div>
                        <div id="browserNotificationDiagnosticsHint" style="font-size:12px;color:#64748b;margin-top:4px;"></div>
                    </div>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <button id="browserNativeNotificationButton" type="button" class="btn-outline-erpro">
                        <i class="bi bi-app-indicator"></i> Testar popup nativo
                    </button>
                    <button type="submit" class="btn-outline-erpro">
                        <i class="bi bi-bell"></i> Enviar teste no portal
                    </button>
                </div>
            </form>

            <form method="POST" action="{{ route('settings.whatsapp-instances.test-transfer-notification', $instance) }}" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;min-width:min(100%, 640px);">
                @csrf
                <div style="flex:1 1 320px;">
                    <label class="form-label-erpro">WhatsApp para teste da transferencia</label>
                    <input type="text" name="test_notification_phone" class="form-control-erpro" value="{{ old('test_notification_phone', $instance->phone_number) }}" placeholder="11999999999">
                    <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                        Usa a mensagem configurada em "Avisar cliente na transferencia de departamento".
                    </div>
                </div>
                <button type="submit" class="btn-outline-erpro">
                    <i class="bi bi-send"></i> Testar WhatsApp
                </button>
            </form>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script>
    const templateProfiles = @json($templateProfiles);
    const messageTemplateProfile = document.getElementById('messageTemplateProfile');
    const applyMessageTemplateButton = document.getElementById('applyMessageTemplateButton');

    const templateFields = {
        auto_reply_message: document.getElementById('autoReplyMessageField'),
        closing_message: document.getElementById('closingMessageField'),
        reopen_department_menu_intro: document.getElementById('reopenDepartmentMenuIntroField'),
        reopen_department_confirmation_message: document.getElementById('reopenDepartmentConfirmationField'),
    };
    const mailTransportField = document.getElementById('mailTransportField');
    const browserNotificationDiagnosticsStatus = document.getElementById('browserNotificationDiagnosticsStatus');
    const browserNotificationDiagnosticsHint = document.getElementById('browserNotificationDiagnosticsHint');
    const portalNotificationTestForm = document.getElementById('portalNotificationTestForm');
    const browserNativeNotificationButton = document.getElementById('browserNativeNotificationButton');
    const testAiSummaryButton = document.getElementById('testAiSummaryButton');
    const aiSummaryTestFeedback = document.getElementById('aiSummaryTestFeedback');
    const aiCredentialSourceField = document.getElementById('aiCredentialSourceField');
    const aiSummaryReadyField = document.getElementById('aiSummaryReadyField');
    const aiLastTestWrapper = document.getElementById('aiLastTestWrapper');
    const aiLastTestField = document.getElementById('aiLastTestField');
    const aiLastTestMessageField = document.getElementById('aiLastTestMessageField');

    function applyTemplateProfile(profileKey) {
        const profile = templateProfiles?.[profileKey];
        if (!profile) return;

        if (templateFields.auto_reply_message) templateFields.auto_reply_message.value = profile.auto_reply_message || '';
        if (templateFields.closing_message) templateFields.closing_message.value = profile.closing_message || '';
        if (templateFields.reopen_department_menu_intro) templateFields.reopen_department_menu_intro.value = profile.reopen_department_menu_intro || '';
        if (templateFields.reopen_department_confirmation_message) templateFields.reopen_department_confirmation_message.value = profile.reopen_department_confirmation_message || '';
    }

    if (applyMessageTemplateButton && messageTemplateProfile) {
        applyMessageTemplateButton.addEventListener('click', function () {
            applyTemplateProfile(messageTemplateProfile.value);
        });
    }

    function syncMailTransportFields() {
        if (!mailTransportField) return;

        const isApi = mailTransportField.value === 'api';

        document.querySelectorAll('.js-mail-smtp-group').forEach((block) => {
            block.style.display = isApi ? 'none' : '';

            block.querySelectorAll('input, select, textarea').forEach((field) => {
                field.disabled = isApi;
            });
        });

        document.querySelectorAll('.js-mail-api-block').forEach((block) => {
            block.style.display = isApi ? '' : 'none';
            block.querySelectorAll('input, select, textarea').forEach((field) => {
                field.disabled = !isApi;
            });
        });
    }

    function updateBrowserNotificationDiagnostics() {
        if (!browserNotificationDiagnosticsStatus || !browserNotificationDiagnosticsHint) {
            return;
        }

        if (!('Notification' in window)) {
            browserNotificationDiagnosticsStatus.textContent = 'Este navegador nao suporta notificacoes nativas.';
            browserNotificationDiagnosticsHint.textContent = 'O portal ainda pode mostrar avisos internos pelo sino e pelo toast na tela.';
            return;
        }

        if (!window.isSecureContext) {
            browserNotificationDiagnosticsStatus.textContent = 'Popup nativo bloqueado por contexto inseguro.';
            browserNotificationDiagnosticsHint.textContent = 'Para notificacoes nativas, abra o portal em HTTPS ou localhost. Em HTTP comum, muitos navegadores bloqueiam esse recurso.';
            return;
        }

        if (Notification.permission === 'granted') {
            browserNotificationDiagnosticsStatus.textContent = 'Notificacoes nativas permitidas neste navegador.';
            browserNotificationDiagnosticsHint.textContent = 'Se ainda assim nao aparecer popup, confira tambem as permissoes do site e as notificacoes do Windows.';
            return;
        }

        if (Notification.permission === 'denied') {
            browserNotificationDiagnosticsStatus.textContent = 'Notificacoes nativas negadas para este site.';
            browserNotificationDiagnosticsHint.textContent = 'Reative a permissao nas configuracoes do navegador para esse dominio e teste novamente.';
            return;
        }

        browserNotificationDiagnosticsStatus.textContent = 'Permissao ainda nao concedida para notificacoes nativas.';
        browserNotificationDiagnosticsHint.textContent = 'Clique em "Testar portal" e, quando o navegador pedir, escolha permitir.';
    }

    function triggerImmediateBrowserNotificationTest() {
        if (!('Notification' in window) || Notification.permission !== 'granted') {
            return false;
        }

        try {
            const notification = new Notification('Teste de notificacao do portal', {
                body: 'Se este popup apareceu, a notificacao nativa do navegador esta funcionando neste dispositivo.',
                tag: 'portal-notification-immediate-test',
            });

            notification.onclick = function () {
                window.focus();
            };

            return true;
        } catch (error) {
            console.warn('Falha ao disparar notificacao imediata de teste.', error);
            return false;
        }
    }

    async function runBrowserNativeNotificationTest() {
        if (!('Notification' in window)) {
            browserNotificationDiagnosticsHint.textContent = 'Este navegador nao oferece a API de notificacoes nativas.';
            return;
        }

        if (!window.isSecureContext) {
            browserNotificationDiagnosticsHint.textContent = 'O popup nativo foi bloqueado porque o portal nao esta em contexto seguro.';
            return;
        }

        if (Notification.permission === 'default') {
            const permission = await Notification.requestPermission();
            updateBrowserNotificationDiagnostics();

            if (permission !== 'granted') {
                browserNotificationDiagnosticsHint.textContent = 'A permissao nao foi concedida. Libere a notificacao do site e teste novamente.';
                return;
            }
        }

        if (Notification.permission === 'denied') {
            browserNotificationDiagnosticsHint.textContent = 'A permissao do site esta negada no navegador. Reative e tente de novo.';
            return;
        }

        const notificationShown = triggerImmediateBrowserNotificationTest();

        browserNotificationDiagnosticsHint.textContent = notificationShown
            ? 'Teste local disparado sem recarregar a pagina. Se o popup nao apareceu, confira o Windows, foco assistido e as notificacoes do navegador no sistema.'
            : 'Nao foi possivel abrir o popup nativo neste momento.';
    }

    async function runAiSummaryConnectionTest() {
        if (!testAiSummaryButton) {
            return;
        }

        const originalHtml = testAiSummaryButton.innerHTML;
        testAiSummaryButton.disabled = true;
        testAiSummaryButton.innerHTML = '<i class="bi bi-arrow-repeat"></i> Testando...';

        if (aiSummaryTestFeedback) {
            aiSummaryTestFeedback.style.display = 'block';
            aiSummaryTestFeedback.style.color = '#64748b';
            aiSummaryTestFeedback.textContent = 'Validando conexao com a OpenAI...';
        }

        try {
            const response = await fetch(testAiSummaryButton.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': testAiSummaryButton.dataset.csrf,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            const data = await response.json();
            const ok = !!data.ok;

            if (aiSummaryTestFeedback) {
                aiSummaryTestFeedback.style.color = ok ? '#166534' : '#991b1b';
                aiSummaryTestFeedback.textContent = data.message || (ok ? 'Conexao validada.' : 'Falha ao validar conexao.');
            }

            if (aiSummaryReadyField) {
                aiSummaryReadyField.style.color = ok ? '#166534' : '#991b1b';
                aiSummaryReadyField.innerHTML = '<strong>Status:</strong> ' + (ok ? 'Ultimo teste com sucesso' : 'Ultimo teste com falha');
            }

            if (aiCredentialSourceField && data.credential_source) {
                aiCredentialSourceField.innerHTML = '<strong>Origem da credencial:</strong> ' + (data.credential_source === 'instance'
                    ? 'Configurada nesta instancia'
                    : 'Fallback do ambiente (.env)');
            }

            if (aiLastTestWrapper && aiLastTestField) {
                aiLastTestWrapper.style.display = 'block';
                aiLastTestField.innerHTML = '<strong>Ultimo teste:</strong> ' + (data.tested_at || '-') + ' - ' + (ok ? 'Sucesso' : 'Falha') + (data.model ? ' - modelo ' + data.model : '');
            }

            if (aiLastTestMessageField) {
                aiLastTestMessageField.style.display = 'block';
                aiLastTestMessageField.textContent = data.message || '';
            }
        } catch (error) {
            if (aiSummaryTestFeedback) {
                aiSummaryTestFeedback.style.display = 'block';
                aiSummaryTestFeedback.style.color = '#991b1b';
                aiSummaryTestFeedback.textContent = 'Nao foi possivel concluir o teste agora.';
            }
        } finally {
            testAiSummaryButton.disabled = false;
            testAiSummaryButton.innerHTML = originalHtml;
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (mailTransportField) {
            mailTransportField.addEventListener('change', syncMailTransportFields);

            if (window.jQuery) {
                jQuery(mailTransportField).on('change', syncMailTransportFields);
            }

            syncMailTransportFields();
        }

        updateBrowserNotificationDiagnostics();

        if (portalNotificationTestForm) {
            portalNotificationTestForm.addEventListener('submit', function () {
                const notificationShown = triggerImmediateBrowserNotificationTest();

                if (notificationShown) {
                    browserNotificationDiagnosticsHint.textContent = 'Teste local disparado. Se o popup nao apareceu, confira o foco assistido do Windows, o modo nao perturbe e as notificacoes do navegador no sistema.';
                }
            });
        }

        if (browserNativeNotificationButton) {
            browserNativeNotificationButton.addEventListener('click', function () {
                runBrowserNativeNotificationTest();
            });
        }

        if (testAiSummaryButton) {
            testAiSummaryButton.addEventListener('click', function () {
                runAiSummaryConnectionTest();
            });
        }
    });
</script>
@endpush
