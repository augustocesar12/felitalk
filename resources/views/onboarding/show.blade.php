@extends('layouts.painel')
@section('title', 'Configuração inicial')

@section('content')
@if(auth()->user()?->isAdmin() && auth()->user()->organization && app(\App\Services\Assistant\AssistantAccess::class)->entitled(auth()->user()->organization))
    <div class="alert alert-info">O Assistente FeliTalk possui configuração independente. <a href="{{ route('assistant.setup') }}">Configurar assistente</a></div>
@endif
@php
    $steps = ['organization' => 'Organização', 'channel' => 'WhatsApp', 'departments' => 'Departamentos', 'team' => 'Equipe', 'operations' => 'Configuração', 'review' => 'Finalização'];
    $currentIndex = array_search($state->current_step, array_keys($steps), true);
@endphp
<style>
    .ob-shell { max-width: 1180px; margin: 0 auto; container-type: inline-size; }
    .ob-stepper { display: grid; grid-template-columns: repeat(6, minmax(120px, 1fr)); gap: 10px; margin: 20px 0 24px; }
    .ob-step { min-width: 0; padding: 12px 10px; border: 1px solid #e7ecef; border-radius: 12px; background: #f7f9fa; color: #667781; text-align: center; font-size: 12px; font-weight: 700; }
    .ob-step.active { border-color: #b7d5ff; background: #eaf3ff; color: #1d4ed8; box-shadow: 0 4px 12px rgba(37, 99, 235, .08); }
    .ob-step.done { border-color: #bbebd2; background: #ecfdf3; color: #137a4a; }
    .ob-grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(260px, .65fr); gap: 20px; align-items: start; }
    .ob-grid > * { min-width: 0; }
    .ob-main-card { padding: clamp(22px, 3vw, 34px); }
    .ob-section-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 10px; }
    .ob-section-heading h2 { margin: 0; color: #17212b; font-size: clamp(24px, 3vw, 31px); line-height: 1.18; letter-spacing: -.025em; }
    .ob-step-badge { flex: 0 0 auto; padding: 6px 10px; border-radius: 999px; background: #eaf3ff; color: #1d4ed8; font-size: 11px; font-weight: 800; letter-spacing: .02em; text-transform: uppercase; }
    .ob-intro { margin: 0 0 24px; padding: 13px 15px; border: 1px solid #dbe8f5; border-radius: 10px; background: #f7fbff; color: #52626d; font-size: 13px; line-height: 1.55; }
    .ob-intro i { margin-right: 6px; color: #2563eb; }
    .ob-form-title { margin: 0 0 4px; color: #263640; font-size: 14px; font-weight: 800; }
    .ob-form-caption { margin: 0 0 16px; color: #71808a; font-size: 12.5px; }
    .ob-organization-form { margin-top: 0; }
    .ob-form-grid-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 18px; }
    .ob-field-full { grid-column: 1 / -1; }
    .ob-field { display: grid; gap: 7px; min-width: 0; color: #34434d; font-size: 12.5px; font-weight: 750; }
    .ob-field input, .ob-shell .stack-form input:not([type="checkbox"]), .ob-shell .stack-form select, .ob-shell .stack-form textarea { width: 100%; min-width: 0; border: 1px solid #ced8dd; border-radius: 9px; background: #fff; color: #17212b; font: inherit; font-weight: 500; outline: none; transition: border-color .15s, box-shadow .15s; }
    .ob-field input, .ob-shell .stack-form input:not([type="checkbox"]), .ob-shell .stack-form select { min-height: 42px; padding: 9px 11px; }
    .ob-shell .stack-form textarea { padding: 10px 11px; resize: vertical; }
    .ob-field input:focus, .ob-shell .stack-form input:focus, .ob-shell .stack-form select:focus, .ob-shell .stack-form textarea:focus { border-color: #4f91e8; box-shadow: 0 0 0 3px rgba(79, 145, 232, .13); }
    .ob-field small { color: #83919a; font-size: 11px; font-weight: 500; line-height: 1.35; }
    .ob-shell .stack-form { display: grid; gap: 14px; margin-top: 18px; }
    .ob-shell .stack-form label { display: grid; gap: 7px; font-weight: 700; }
    .ob-shell .stack-form label.check-line { display: inline-flex; align-items: center; gap: 9px; width: fit-content; min-height: 28px; font-size: 13px; font-weight: 600; cursor: pointer; }
    .ob-shell .stack-form label.check-line input[type="checkbox"] { flex: 0 0 18px; width: 18px; min-width: 18px; height: 18px; min-height: 18px; margin: 0; padding: 0; border-radius: 4px; cursor: pointer; }
    .ob-shell .stack-form button { justify-self: start; }
    .ob-options { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 24px; }
    .ob-options-label { margin: 0 0 9px; color: #34434d; font-size: 12.5px; font-weight: 750; }
    .ob-entity-form { padding: 17px; border: 1px solid #e2e9ed; border-radius: 11px; background: #fbfcfd; }
    .ob-entity-heading { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 2px; }
    .ob-entity-heading strong { color: #263640; font-size: 14px; }
    .ob-entity-heading span { padding: 3px 7px; border-radius: 999px; background: #eaf3ff; color: #1d4ed8; font-size: 11px; font-weight: 700; }
    .ob-section-divider { margin: 24px 0 18px; border: 0; border-top: 1px solid #e2e9ed; }
    .ob-section-subtitle { margin: 0; color: #263640; font-size: 18px; font-weight: 750; }
    .ob-progress-card { overflow-wrap: anywhere; }
    .ob-progress-card h3 { margin: 0 0 14px; font-size: 17px; }
    .ob-progress-card p { margin: 0 0 10px; color: #52626d; font-size: 13px; line-height: 1.5; }
    .ob-progress-card .ob-progress-status { display: inline-block; padding: 5px 9px; border-radius: 999px; background: #eaf3ff; color: #1d4ed8; font-size: 12px; font-weight: 750; }
    .ob-form-footer { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-top: 20px; padding-top: 18px; border-top: 1px solid #e9eef1; }
    .ob-form-note { margin: 0; color: #7a8992; font-size: 11.5px; line-height: 1.4; }
    .ob-license-summary { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin-top: 22px; padding: 16px 18px; border: 1px solid #dce9e4; border-radius: 11px; background: #f7fcfa; }
    .ob-license-copy { display: grid; gap: 3px; min-width: 0; }
    .ob-license-copy span { color: #667781; font-size: 11px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
    .ob-license-copy strong { overflow-wrap: anywhere; color: #1f3430; font-size: 14px; }
    .ob-status-ok { display: inline-flex; align-items: center; gap: 6px; flex: 0 0 auto; padding: 7px 10px; border-radius: 999px; background: #dcfce7; color: #166534; font-size: 11.5px; font-weight: 800; }
    .ob-list { display: grid; gap: 10px; }
    .ob-row { display: flex; justify-content: space-between; gap: 12px; padding: 12px 0; border-bottom: 1px solid #e5e7eb; }
    .ob-actions { display: flex; gap: 9px; flex-wrap: wrap; margin-top: 22px; }
    @container (max-width: 980px) {
        .ob-grid { grid-template-columns: 1fr; }
        .ob-stepper { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @media (max-width: 1040px) {
        .ob-stepper { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .ob-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 620px) {
        .ob-stepper { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .ob-main-card { padding: 20px 16px; }
        .ob-section-heading, .ob-form-footer, .ob-license-summary { align-items: stretch; flex-direction: column; }
        .ob-form-grid-fields { grid-template-columns: 1fr; gap: 14px; }
        .ob-options { flex-direction: column; align-items: flex-start; gap: 10px; }
        .ob-form-footer .btn-outline-erpro, .ob-actions .btn-primary-erpro, .ob-actions .btn-outline-erpro { width: 100%; justify-content: center; }
        .ob-status-ok { align-self: flex-start; }
        .ob-row { align-items: flex-start; flex-direction: column; }
    }
</style>
<div class="ob-shell">
    <div class="page-header"><div><h1>Configuração inicial</h1><p>O progresso é salvo automaticamente e pode ser retomado neste dispositivo ou em outro.</p></div></div>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger"><ul style="margin:0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    <section class="erpro-card" style="margin:18px 0;padding:20px">
        <h2>Recursos contratados e próximos passos</h2>
        <p>A configuração básica da empresa é independente da ativação de agenda e automações. Uma licença ativa não confirma que esses recursos estão operacionais.</p>
        <div class="ob-list">
            @foreach($readiness['capabilities'] as $item)
                <div class="ob-row">
                    <div><strong>{{ $item['label'] }}</strong><p style="margin:4px 0;color:#64748b">{{ $item['detail'] }}</p></div>
                    <span>{{ $item['status_label'] }}</span>
                </div>
            @endforeach
        </div>
        <p>Clientes existentes podem configurar novos recursos sem refazer o cadastro inicial. A configuração e a ativação da automação permanecem sob controle da administração autorizada.</p>
    </section>

    <div class="ob-stepper" aria-label="Progresso do onboarding">
        @foreach($steps as $key => $label)
            @php $index = array_search($key, array_keys($steps), true); @endphp
            <div class="ob-step {{ $index < $currentIndex || $state->status === 'completed' ? 'done' : ($key === $state->current_step ? 'active' : '') }}">{{ $index + 1 }}. {{ $label }}</div>
        @endforeach
    </div>

    @if(!$diagnostics['application_registration'])
        <div class="erpro-card"><h2 style="font-size:20px">Aplicação aguardando registro</h2><p>O FeliTalk ainda está concluindo o registro seguro com o Control Plane do ERPRO.</p></div>
    @elseif(!$diagnostics['provisioning'])
        <div class="erpro-card"><h2 style="font-size:20px">Preparando sua organização</h2><p>O produto foi contratado e o tenant está sendo provisionado. Uma nova tentativa ocorrerá automaticamente quando necessário.</p><span class="badge-erpro badge-gray">{{ $organization->provisioning_status }}</span></div>
    @elseif($organization->licensing_status !== 'licensed')
        <div class="erpro-card">
            <h2 style="font-size:20px">Aguardando liberação no ERPRO</h2>
            <p>A configuração foi preservada, mas só poderá ser concluída quando a licença estiver ativa. Nenhum dado será apagado.</p>
            <span class="badge-erpro badge-gray">{{ str_replace('_', ' ', $organization->licensing_status) }}</span>
        </div>
    @elseif($state->status === 'not_started')
        <div class="erpro-card"><h2 style="font-size:20px">Vamos preparar o FeliTalk</h2><p>Você configurará o canal, os departamentos e a equipe usando os recursos já existentes.</p>
            <form method="post" action="{{ route('onboarding.start') }}">@csrf<button class="btn-primary-erpro">Iniciar configuração</button></form></div>
    @else
        <div class="ob-grid">
            <section class="erpro-card ob-main-card">
                @if($state->current_step === 'organization')
                    <div class="ob-section-heading">
                        <div><h2>Organização e licença</h2></div>
                        <span class="ob-step-badge">Etapa 1 de 6</span>
                    </div>
                    <p class="ob-intro"><i class="bi bi-info-circle"></i>Os dados disponíveis foram pré-preenchidos pelo ERPRO. Informações locais existentes são preservadas quando uma sincronização não possui um valor novo.</p>
                    <form method="post" action="{{ route('onboarding.organization.update') }}" class="stack-form ob-organization-form">@csrf @method('PUT')
                        <div>
                            <h3 class="ob-form-title">Dados cadastrais</h3>
                            <p class="ob-form-caption">Revise as informações da empresa antes de avançar para a conexão do WhatsApp.</p>
                        </div>
                        <div class="ob-form-grid-fields">
                            <label class="ob-field">Nome da empresa<input name="name" value="{{ old('name', $organization->name) }}" autocomplete="organization" required><small>Nome exibido no FeliTalk.</small></label>
                            <label class="ob-field">Razão social<input name="legal_name" value="{{ old('legal_name', $organization->legal_name) }}" autocomplete="organization"><small>Nome jurídico cadastrado no ERPRO.</small></label>
                            <label class="ob-field">CNPJ/CPF<input name="document" value="{{ old('document', $organization->document) }}" inputmode="numeric" required><small>Documento fiscal da organização.</small></label>
                            <label class="ob-field">E-mail principal<input type="email" name="email" value="{{ old('email', $organization->email) }}" autocomplete="email" required><small>Contato institucional da empresa.</small></label>
                            <label class="ob-field">Telefone<input name="phone" value="{{ old('phone', $organization->phone) }}" inputmode="tel" autocomplete="tel"><small>Inclua DDD e código do país quando aplicável.</small></label>
                            <label class="ob-field">Fuso horário<input name="timezone" value="{{ old('timezone', $organization->timezone ?: 'America/Sao_Paulo') }}" autocomplete="off" required><small>Utilizado em horários, filas e relatórios.</small></label>
                        </div>
                        <div class="ob-form-footer">
                            <p class="ob-form-note">Você poderá revisar esses dados posteriormente nas configurações da organização.</p>
                            <button class="btn-outline-erpro"><i class="bi bi-check2"></i> Salvar alterações</button>
                        </div>
                    </form>
                    <div class="ob-license-summary">
                        <div class="ob-license-copy"><span>Plano contratado</span><strong>{{ $organization->planLabel() }}</strong></div>
                        <span class="ob-status-ok"><i class="bi bi-patch-check-fill"></i> Licença ativa</span>
                    </div>
                @elseif($state->current_step === 'channel')
                    <h2>Conecte o WhatsApp</h2><p>Os providers abaixo são exibidos conforme os entitlements liberados pelo ERPRO.</p>
                    @if($metaAllowed)
                        @include('settings.whatsapp-instances.partials.meta-channel-name')
                    @endif
                    <div id="metaSignupStatus" role="status" style="font-size:13px;color:#475569;margin:8px 0"></div>
                    @if($metaAllowed)<button type="button" id="metaSignupButton" class="btn-primary-erpro">Conectar com a Meta</button>@endif
                    @if($evolutionAllowed)<button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal" data-connection-intent="add">Adicionar canal por QR Code</button>@endif
                    @if(!$metaAllowed && !$evolutionAllowed)<div class="alert alert-warning">Nenhum provider de WhatsApp está liberado nesta licença.</div>@endif
                    @foreach($instances as $instance)
                        <div class="ob-row" style="flex-wrap:wrap;gap:10px;">
                            <div><strong>{{ $instance->name }}</strong><div>@include('settings.whatsapp-instances.partials.phone-number')</div></div>
                            <span>{{ $instance->status === 'connected' ? 'Conectado' : 'Precisa de atenção' }}</span>
                            @if(auth()->user()->canManageWhatsappInstances())
                                <div style="flex-basis:100%;">@include('settings.whatsapp-instances.partials.instance-actions', ['instanceReturnTo' => 'onboarding'])</div>
                            @endif
                        </div>
                    @endforeach
                @elseif($state->current_step === 'departments')
                    <h2>Departamentos</h2><p>O menu inicial continuará sendo construído dinamicamente a partir destes departamentos.</p>
                    @foreach($departments as $department)
                        <form method="post" action="{{ route('onboarding.departments.update', $department) }}" class="stack-form ob-entity-form">@csrf @method('PUT')
                            <div class="ob-entity-heading"><strong>{{ $department->name }}</strong>@if($department->is_default)<span>Padrão</span>@endif</div>
                            <div class="ob-form-grid-fields">
                                <label class="ob-field">Nome<input name="name" value="{{ $department->name }}" required></label>
                                <label class="ob-field">Ordem de exibição<input type="number" min="0" name="sort_order" value="{{ $department->sort_order }}"></label>
                                <label class="ob-field ob-field-full">Descrição<input name="description" value="{{ $department->description }}" placeholder="Descreva quando encaminhar para este departamento"></label>
                            </div>
                            <div class="ob-options">
                                <label class="check-line"><input type="checkbox" name="is_active" value="1" @checked($department->is_active)> Ativo</label>
                                <label class="check-line"><input type="checkbox" name="is_public_entry" value="1" @checked($department->is_public_entry)> Exibir no menu inicial</label>
                            </div>
                            <button class="btn-outline-erpro">Atualizar {{ $department->name }}</button>
                        </form>
                        @if(!$department->is_default)
                            <form method="post" action="{{ route('onboarding.departments.destroy', $department) }}" style="margin:8px 0 14px">@csrf @method('DELETE')<button class="btn-outline-erpro" onclick="return confirm('Remover este departamento?')">Remover {{ $department->name }}</button></form>
                        @endif
                    @endforeach
                    <hr class="ob-section-divider">
                    <h3 class="ob-section-subtitle">Novo departamento</h3>
                    <form method="post" action="{{ route('onboarding.departments.store') }}" class="stack-form">@csrf
                        <div class="ob-form-grid-fields">
                            <label class="ob-field">Nome<input name="name" placeholder="Ex.: Financeiro" required></label>
                            <label class="ob-field">Ordem de exibição<input type="number" name="sort_order" min="0" value="{{ $departments->count() }}"></label>
                            <label class="ob-field ob-field-full">Descrição<input name="description" placeholder="Descreva quando encaminhar para este departamento"></label>
                        </div>
                        <div class="ob-options">
                            <label class="check-line"><input type="checkbox" name="is_active" value="1" checked> Ativo</label>
                            <label class="check-line"><input type="checkbox" name="is_public_entry" value="1"> Exibir no menu inicial</label>
                        </div>
                        <button class="btn-outline-erpro">Adicionar departamento</button>
                    </form>
                @elseif($state->current_step === 'team')
                    <h2>Equipe</h2><p>Convide usuários e vincule-os aos departamentos sem sair do onboarding.</p>
                    @foreach($users as $member)<div class="ob-row"><span>{{ $member->name }}</span><span>{{ $member->systemRoleLabel() }}</span></div>@endforeach
                    <form method="post" action="{{ route('onboarding.team.store') }}" class="stack-form">@csrf
                        <div class="ob-form-grid-fields">
                            <label class="ob-field">Nome<input name="name" placeholder="Nome do membro" required></label>
                            <label class="ob-field">E-mail<input type="email" name="email" placeholder="email@empresa.com" required></label>
                            <label class="ob-field ob-field-full">Perfil<select name="role" required>@foreach($roles as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                        </div>
                        <div><p class="ob-options-label">Departamentos</p><div class="ob-options">@foreach($departments as $department)<label class="check-line"><input type="checkbox" name="department_ids[]" value="{{ $department->id }}"> {{ $department->name }}</label>@endforeach</div></div>
                        <button class="btn-outline-erpro">Convidar membro</button>
                    </form>
                @elseif($state->current_step === 'operations')
                    <h2>Configuração operacional</h2><p>Defina a mensagem e o comportamento inicial. Configurações avançadas continuam disponíveis depois.</p>
                    <form method="post" action="{{ route('onboarding.operations.update') }}" class="stack-form">@csrf @method('PUT')
                        <label>Departamento<select name="department_id">@foreach($departments as $department)<option value="{{ $department->id }}" @selected($defaultDepartment?->id === $department->id)>{{ $department->name }}</option>@endforeach</select></label>
                        <label>Mensagem inicial<textarea name="initial_message" rows="5">{{ old('initial_message', $defaultDepartment?->initial_message) }}</textarea></label>
                        <div class="ob-options">
                            <label class="check-line"><input type="checkbox" name="is_public_entry" value="1" @checked($defaultDepartment?->is_public_entry)> Exibir no menu inicial</label>
                            <label class="check-line"><input type="checkbox" name="show_attendant_name_on_messages" value="1" @checked($defaultDepartment?->show_attendant_name_on_messages)> Mostrar nome do atendente</label>
                        </div>
                        <button class="btn-outline-erpro">Salvar configuração</button>
                    </form>
                @else
                    <h2>Diagnóstico final</h2>
                    @foreach($diagnostics as $key => $ok)
                        <div class="ob-row"><span>{{ ['application_registration'=>'Registro da aplicação','provisioning'=>'Provisionamento','license'=>'Licença','tenant'=>'Tenant','organization'=>'Dados da organização','channel'=>'WhatsApp','webhook'=>'Webhook','departments'=>'Departamentos','administrator'=>'Equipe','permissions'=>'Permissões','operations'=>'Configuração operacional','felimeet'=>'FeliMeet'][$key] }}</span>
                            <strong>{{ $key === 'felimeet' ? ($ok ? 'Disponível — configuração posterior' : 'Não contratado') : ($ok ? 'OK' : 'Pendente') }}</strong></div>
                    @endforeach
                    <form method="post" action="{{ route('onboarding.complete') }}" class="ob-actions">@csrf<button class="btn-primary-erpro">Concluir e acessar o FeliTalk</button></form>
                @endif

                @if($state->current_step !== 'review' && $state->status !== 'completed')
                    <form method="post" action="{{ route('onboarding.steps.complete', $state->current_step) }}" class="ob-actions">@csrf<button class="btn-primary-erpro">Salvar e continuar</button><a class="btn-outline-erpro" href="{{ route('onboarding.show') }}">Continuar depois</a></form>
                    @php $previous = $currentIndex > 0 ? array_keys($steps)[$currentIndex - 1] : null; @endphp
                    @if($previous)<form method="post" action="{{ route('onboarding.steps.revisit', $previous) }}" style="margin-top:9px">@csrf<button class="btn-outline-erpro">Voltar</button></form>@endif
                @endif
            </section>
            <aside class="erpro-card ob-progress-card"><h3>Progresso salvo</h3><p>Status: <span class="ob-progress-status">{{ ['not_started' => 'Não iniciado', 'in_progress' => 'Em andamento', 'completed' => 'Concluído', 'blocked' => 'Bloqueado', 'error' => 'Erro'][$state->status] ?? $state->status }}</span></p><p>Última atividade: {{ optional($state->last_activity_at)->format('d/m/Y H:i') ?: 'agora' }}</p>
                @if($state->last_error)<div class="alert alert-warning">{{ $state->last_error }}</div>@endif
                <p style="color:#64748b;font-size:13px">Alterações futuras em canais, departamentos ou equipe continuam disponíveis nas telas normais e não reiniciam este onboarding.</p></aside>
        </div>
    @endif
</div>
@if($evolutionAllowed)@include('settings.whatsapp-instances.partials.qr-onboarding')@endif
@endsection

@if($metaAllowed)
@push('scripts')
<script src="{{ asset('js/meta-embedded-signup.js') }}?v={{ filemtime(public_path('js/meta-embedded-signup.js')) }}" data-organization-id="{{ auth()->user()?->organization_id }}" data-configuration-url="{{ route('settings.whatsapp.meta.configuration') }}" data-diagnostics-url="{{ route('settings.whatsapp.meta.diagnostics') }}" data-connect-url="{{ route('settings.whatsapp.meta.connect') }}" data-return-to="onboarding"></script>
@endpush
@endif
