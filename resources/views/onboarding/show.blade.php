@extends('layouts.painel')
@section('title', 'Configuração inicial')

@section('content')
@php
    $steps = ['organization' => 'Organização', 'channel' => 'WhatsApp', 'departments' => 'Departamentos', 'team' => 'Equipe', 'operations' => 'Configuração', 'review' => 'Finalização'];
    $currentIndex = array_search($state->current_step, array_keys($steps), true);
@endphp
<style>
    .ob-shell{max-width:1050px;margin:0 auto}.ob-stepper{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin:20px 0}.ob-step{padding:12px 8px;border-radius:12px;background:#f1f5f9;color:#64748b;text-align:center;font-size:12px;font-weight:700}.ob-step.active{background:#dbeafe;color:#1d4ed8}.ob-step.done{background:#dcfce7;color:#166534}.ob-grid{display:grid;grid-template-columns:1.2fr .8fr;gap:18px}.ob-list{display:grid;gap:10px}.ob-row{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid #e5e7eb}.ob-actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:18px}@media(max-width:760px){.ob-stepper{grid-template-columns:repeat(2,1fr)}.ob-grid{grid-template-columns:1fr}.ob-row{align-items:flex-start;flex-direction:column}}
</style>
<div class="ob-shell">
    <div class="page-header"><div><h1>Configuração inicial</h1><p>O progresso é salvo automaticamente e pode ser retomado neste dispositivo ou em outro.</p></div></div>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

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
            <section class="erpro-card">
                @if($state->current_step === 'organization')
                    <h2>Organização e licença</h2>
                    <div class="ob-list">
                        <div class="ob-row"><span>Empresa</span><strong>{{ $organization->name }}</strong></div>
                        <div class="ob-row"><span>Produto</span><strong>FeliTalk</strong></div>
                        <div class="ob-row"><span>Plano</span><strong>{{ $organization->planLabel() }}</strong></div>
                        <div class="ob-row"><span>Status</span><span class="badge-erpro badge-green">Licenciado</span></div>
                    </div>
                @elseif($state->current_step === 'channel')
                    <h2>Conecte o WhatsApp</h2><p>Os providers abaixo são exibidos conforme os entitlements liberados pelo ERPRO.</p>
                    @if($metaAllowed)<a class="btn-primary-erpro" href="{{ route('settings.whatsapp-instances.index') }}">Conectar com a Meta</a>@endif
                    @if($evolutionAllowed)<a class="btn-outline-erpro" href="{{ route('settings.whatsapp-instances.index') }}">Conectar por QR Code</a>@endif
                    @if(!$metaAllowed && !$evolutionAllowed)<div class="alert alert-warning">Nenhum provider de WhatsApp está liberado nesta licença.</div>@endif
                    @foreach($instances as $instance)<div class="ob-row"><span>{{ $instance->name }}</span><strong>{{ $instance->status === 'connected' ? 'Conectado' : 'Precisa de atenção' }}</strong></div>@endforeach
                @elseif($state->current_step === 'departments')
                    <h2>Departamentos</h2><p>O menu inicial continuará sendo construído dinamicamente a partir destes departamentos.</p>
                    @foreach($departments as $department)<div class="ob-row"><span>{{ $department->name }}</span><span>{{ $department->is_active ? 'Ativo' : 'Inativo' }}</span></div>@endforeach
                    <a class="btn-outline-erpro" href="{{ route('settings.departments.index') }}">Gerenciar departamentos</a>
                @elseif($state->current_step === 'team')
                    <h2>Equipe</h2><p>O administrador atual já faz parte da equipe. Use o cadastro existente para adicionar outros usuários e vinculá-los aos departamentos.</p>
                    @foreach($users as $member)<div class="ob-row"><span>{{ $member->name }}</span><span>{{ $member->systemRoleLabel() }}</span></div>@endforeach
                    <a class="btn-outline-erpro" href="{{ route('settings.attendants.index') }}">Gerenciar equipe</a>
                @elseif($state->current_step === 'operations')
                    <h2>Configuração operacional</h2><p>Revise horários, mensagens, responsáveis, visibilidade, SLA e regras básicas nas configurações já existentes dos departamentos.</p>
                    <a class="btn-outline-erpro" href="{{ route('settings.departments.index') }}">Revisar configurações</a>
                @else
                    <h2>Diagnóstico final</h2>
                    @foreach($diagnostics as $key => $ok)
                        <div class="ob-row"><span>{{ ['application_registration'=>'Registro da aplicação','provisioning'=>'Provisionamento','license'=>'Licença','tenant'=>'Organização','channel'=>'WhatsApp','webhook'=>'Webhook','departments'=>'Departamentos','administrator'=>'Equipe','permissions'=>'Permissões','felimeet'=>'FeliMeet'][$key] }}</span>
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
            <aside class="erpro-card"><h3>Progresso persistente</h3><p>Status: <strong>{{ $state->status }}</strong></p><p>Última atividade: {{ optional($state->last_activity_at)->format('d/m/Y H:i') ?: 'agora' }}</p>
                @if($state->last_error)<div class="alert alert-warning">{{ $state->last_error }}</div>@endif
                <p style="color:#64748b;font-size:13px">Alterações futuras em canais, departamentos ou equipe continuam disponíveis nas telas normais e não reiniciam este onboarding.</p></aside>
        </div>
    @endif
</div>
@endsection
