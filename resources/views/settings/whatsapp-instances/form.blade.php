@extends('layouts.painel')
@section('title', $isEdit ? 'Editar Instancia WhatsApp' : 'Nova Instancia WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $isEdit ? 'Editar instancia WhatsApp' : 'Nova instancia WhatsApp' }}</h1>
        <p>A chave da API fica criptografada e nao e exibida apos salvar.</p>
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
            $templateProfiles = \App\Services\WhatsApp\AutomationSettingsService::templateProfiles();
        @endphp

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label-erpro">Nome</label>
                <input type="text" name="name" class="form-control-erpro" value="{{ old('name', $instance->name) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Provider</label>
                <select name="provider" class="form-control-erpro" required>
                    @foreach(['evolution_go' => 'Evolution Go', 'evolution_api' => 'Evolution API', 'whatsapp_cloud_api' => 'WhatsApp Cloud API'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('provider', $instance->provider) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Instance key</label>
                <input type="text" name="instance_key" class="form-control-erpro" value="{{ old('instance_key', $instance->instance_key) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Base URL</label>
                <input type="url" name="base_url" class="form-control-erpro" value="{{ old('base_url', $instance->base_url) }}" placeholder="https://evolution.seudominio.com" required>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">API key</label>
                <input type="password" name="api_key" class="form-control-erpro" value="" autocomplete="new-password" @required(! $isEdit)>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    {{ $isEdit ? 'Deixe em branco para manter a chave atual.' : 'A chave sera salva criptografada.' }}
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Telefone</label>
                <input type="text" name="phone_number" class="form-control-erpro" value="{{ old('phone_number', $instance->phone_number) }}" placeholder="5511999999999">
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Status</label>
                <select name="status" class="form-control-erpro" required>
                    @foreach(['pending' => 'Pendente', 'connected' => 'Conectada', 'disconnected' => 'Desconectada', 'error' => 'Erro'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('status', $instance->status) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Ativa</label>
                <select name="is_active" class="form-control-erpro">
                    <option value="1" @selected((string) old('is_active', (int) $instance->is_active) === '1')>Sim</option>
                    <option value="0" @selected((string) old('is_active', (int) $instance->is_active) === '0')>Nao</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label-erpro">Timeout de envio para Evolution</label>
                <input type="number" min="5" max="120" name="send_timeout_seconds" class="form-control-erpro" value="{{ old('send_timeout_seconds', $automationSettings['send_timeout_seconds']) }}" required>
                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                    Em segundos. Aumente se a Evolution responder lentamente ao <code>sendText</code>.
                </div>
            </div>

            <div class="col-12">
                <hr style="margin:8px 0 2px;">
            </div>

            <div class="col-12">
                <ul class="nav nav-tabs" id="instanceConfigTabs" role="tablist" style="border-bottom:1px solid #dbe3f0;">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="automations-tab" data-bs-toggle="tab" data-bs-target="#automations-pane" type="button" role="tab" aria-controls="automations-pane" aria-selected="true">
                            Automacoes
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="variables-tab" data-bs-toggle="tab" data-bs-target="#variables-pane" type="button" role="tab" aria-controls="variables-pane" aria-selected="false">
                            Variaveis
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="instanceConfigTabsContent" style="padding-top:18px;">
                    <div class="tab-pane fade show active" id="automations-pane" role="tabpanel" aria-labelledby="automations-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Mensagens automaticas</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Voce pode usar os placeholders <code>{department}</code>, <code>{contact_name}</code> e <code>{organization_name}</code>.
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
                                    Escolha um modelo base e aplique os textos prontos. Depois voce pode personalizar livremente.
                                </div>
                            </div>
                            <div class="col-md-4" style="display:flex;align-items:end;">
                                <button type="button" id="applyMessageTemplateButton" class="btn-outline-erpro" style="width:100%;">
                                    Aplicar modelo
                                </button>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Saudacao inicial</label>
                                <select name="auto_reply_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('auto_reply_enabled', (int) $automationSettings['auto_reply_enabled']) === '1')>Ativada</option>
                                    <option value="0" @selected((string) old('auto_reply_enabled', (int) $automationSettings['auto_reply_enabled']) === '0')>Desativada</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Intervalo minimo entre respostas</label>
                                <input type="number" min="0" max="10080" name="auto_reply_cooldown_minutes" class="form-control-erpro" value="{{ old('auto_reply_cooldown_minutes', $automationSettings['auto_reply_cooldown_minutes']) }}" required>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Em minutos. Use 360 para limitar a uma saudacao a cada 6 horas.
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem inicial</label>
                                <textarea id="autoReplyMessageField" name="auto_reply_message" rows="3" class="form-control-erpro" maxlength="2000">{{ old('auto_reply_message', $automationSettings['auto_reply_message']) }}</textarea>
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
                                <h3 style="font-size:16px;margin:4px 0 0;">Fluxo pos-encerramento</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    Quando o cliente voltar a falar depois do encerramento, voce pode exibir um menu de departamentos.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Menu de departamentos apos encerramento</label>
                                <select name="reopen_department_menu_enabled" class="form-control-erpro">
                                    <option value="1" @selected((string) old('reopen_department_menu_enabled', (int) $automationSettings['reopen_department_menu_enabled']) === '1')>Ativado</option>
                                    <option value="0" @selected((string) old('reopen_department_menu_enabled', (int) $automationSettings['reopen_department_menu_enabled']) === '0')>Desativado</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Introducao do menu</label>
                                <textarea id="reopenDepartmentMenuIntroField" name="reopen_department_menu_intro" rows="2" class="form-control-erpro" maxlength="2000">{{ old('reopen_department_menu_intro', $automationSettings['reopen_department_menu_intro']) }}</textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Mensagem de confirmacao do departamento</label>
                                <textarea id="reopenDepartmentConfirmationField" name="reopen_department_confirmation_message" rows="2" class="form-control-erpro" maxlength="2000">{{ old('reopen_department_confirmation_message', $automationSettings['reopen_department_confirmation_message']) }}</textarea>
                            </div>

                            <div class="col-12">
                                <hr style="margin:8px 0 2px;">
                            </div>

                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Encaminhamento automatico</h3>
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
                                <textarea name="keyword_routing_rules" rows="6" class="form-control-erpro" maxlength="6000" placeholder="boleto, mensalidade => Financeiro&#10;matricula, inscricao => Comercial / Matriculas&#10;historico, declaracao => Secretaria">{{ old('keyword_routing_rules', $automationSettings['keyword_routing_rules']) }}</textarea>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade" id="variables-pane" role="tabpanel" aria-labelledby="variables-tab" tabindex="0">
                        <div class="row g-3">
                            <div class="col-12">
                                <h3 style="font-size:16px;margin:4px 0 0;">Variaveis para respostas</h3>
                                <div style="font-size:12px;color:#6b7280;">
                                    No chat, o atendente pode digitar <code>/</code> para abrir o menu de variaveis. Cadastre atalhos fixos como <code>pix</code>, <code>site</code> e <code>portal_cliente</code>.
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Variaveis personalizadas</label>
                                <textarea name="custom_message_variables" rows="10" class="form-control-erpro" maxlength="6000" placeholder="pix = Chave Pix da organizacao&#10;site = https://empresa.exemplo.com.br&#10;portal_cliente = https://portal.exemplo.com">{{ old('custom_message_variables', $automationSettings['custom_message_variables']) }}</textarea>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">
                                    Use uma variavel por linha no formato <code>atalho = valor</code>. Depois o atendente pode inserir no chat com <code>/atalho</code>.
                                </div>
                            </div>
                            <div class="col-12">
                                <div style="padding:14px 16px;border:1px dashed #cbd5e1;border-radius:14px;background:#f8fafc;font-size:12px;color:#475569;">
                                    Variaveis dinamicas ja disponiveis no chat: <code>/nome</code>, <code>/primeiro_nome</code>, <code>/telefone</code>, <code>/atendente</code>, <code>/departamento</code>, <code>/organizacao</code>, <code>/site</code>, <code>/documento_organizacao</code>, <code>/telefone_organizacao</code> e <code>/email_organizacao</code>.
                                    Aliases antigos continuam funcionando: <code>/escola</code>, <code>/cnpj</code>, <code>/telefone_escola</code> e <code>/email_escola</code>.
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
</script>
@endpush
