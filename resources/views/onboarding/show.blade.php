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
    @if($errors->any())<div class="alert alert-danger"><ul style="margin:0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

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
                    <p>Os dados disponíveis foram pré-preenchidos pelo ERPRO. Valores locais existentes não são sobrescritos por campos vazios em sincronizações futuras.</p>
                    <form method="post" action="{{ route('onboarding.organization.update') }}" class="stack-form">@csrf @method('PUT')
                        <label>Nome da empresa<input name="name" value="{{ old('name', $organization->name) }}" required></label>
                        <label>Razão social<input name="legal_name" value="{{ old('legal_name', $organization->legal_name) }}"></label>
                        <label>CNPJ/CPF<input name="document" value="{{ old('document', $organization->document) }}" required></label>
                        <label>E-mail principal<input type="email" name="email" value="{{ old('email', $organization->email) }}" required></label>
                        <label>Telefone<input name="phone" value="{{ old('phone', $organization->phone) }}"></label>
                        <label>Timezone<input name="timezone" value="{{ old('timezone', $organization->timezone ?: 'America/Sao_Paulo') }}" required></label>
                        <button class="btn-outline-erpro">Salvar dados</button>
                    </form>
                    <div class="ob-row"><span>Plano / licença</span><strong>{{ $organization->planLabel() }} · Licenciado</strong></div>
                @elseif($state->current_step === 'channel')
                    <h2>Conecte o WhatsApp</h2><p>Os providers abaixo são exibidos conforme os entitlements liberados pelo ERPRO.</p>
                    <div id="metaSignupStatus" role="status" style="font-size:13px;color:#475569;margin:8px 0"></div>
                    @if($metaAllowed)<button type="button" id="metaSignupButton" class="btn-primary-erpro">Conectar com a Meta</button>@endif
                    @if($evolutionAllowed)<button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal">Conectar por QR Code</button>@endif
                    @if(!$metaAllowed && !$evolutionAllowed)<div class="alert alert-warning">Nenhum provider de WhatsApp está liberado nesta licença.</div>@endif
                    @foreach($instances as $instance)<div class="ob-row"><span>{{ $instance->name }}</span><strong>{{ $instance->status === 'connected' ? 'Conectado' : 'Precisa de atenção' }}</strong></div>@endforeach
                @elseif($state->current_step === 'departments')
                    <h2>Departamentos</h2><p>O menu inicial continuará sendo construído dinamicamente a partir destes departamentos.</p>
                    @foreach($departments as $department)
                        <form method="post" action="{{ route('onboarding.departments.update', $department) }}" class="stack-form" style="border-bottom:1px solid #e5e7eb;padding-bottom:14px;margin-bottom:14px">@csrf @method('PUT')
                            <input name="name" value="{{ $department->name }}" required><input name="description" value="{{ $department->description }}" placeholder="Descrição">
                            <input type="number" min="0" name="sort_order" value="{{ $department->sort_order }}"><label class="check-line"><input type="checkbox" name="is_active" value="1" @checked($department->is_active)> Ativo</label><label class="check-line"><input type="checkbox" name="is_public_entry" value="1" @checked($department->is_public_entry)> Exibir no menu inicial</label>
                            <button class="btn-outline-erpro">Atualizar {{ $department->name }}</button>
                        </form>
                        @if(!$department->is_default)
                            <form method="post" action="{{ route('onboarding.departments.destroy', $department) }}" style="margin:-8px 0 14px">@csrf @method('DELETE')<button class="btn-outline-erpro" onclick="return confirm('Remover este departamento?')">Remover</button></form>
                        @endif
                    @endforeach
                    <h3>Novo departamento</h3><form method="post" action="{{ route('onboarding.departments.store') }}" class="stack-form">@csrf<input name="name" placeholder="Nome" required><input name="description" placeholder="Descrição"><input type="number" name="sort_order" min="0" value="{{ $departments->count() }}"><label class="check-line"><input type="checkbox" name="is_active" value="1" checked> Ativo</label><label class="check-line"><input type="checkbox" name="is_public_entry" value="1"> Exibir no menu inicial</label><button class="btn-outline-erpro">Adicionar departamento</button></form>
                @elseif($state->current_step === 'team')
                    <h2>Equipe</h2><p>Convide usuários e vincule-os aos departamentos sem sair do onboarding.</p>
                    @foreach($users as $member)<div class="ob-row"><span>{{ $member->name }}</span><span>{{ $member->systemRoleLabel() }}</span></div>@endforeach
                    <form method="post" action="{{ route('onboarding.team.store') }}" class="stack-form">@csrf
                        <input name="name" placeholder="Nome" required><input type="email" name="email" placeholder="E-mail" required>
                        <select name="role" required>@foreach($roles as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        <div>@foreach($departments as $department)<label class="check-line"><input type="checkbox" name="department_ids[]" value="{{ $department->id }}"> {{ $department->name }}</label>@endforeach</div>
                        <button class="btn-outline-erpro">Convidar membro</button>
                    </form>
                @elseif($state->current_step === 'operations')
                    <h2>Configuração operacional</h2><p>Defina a mensagem e o comportamento inicial. Configurações avançadas continuam disponíveis depois.</p>
                    <form method="post" action="{{ route('onboarding.operations.update') }}" class="stack-form">@csrf @method('PUT')
                        <label>Departamento<select name="department_id">@foreach($departments as $department)<option value="{{ $department->id }}" @selected($defaultDepartment?->id === $department->id)>{{ $department->name }}</option>@endforeach</select></label>
                        <label>Mensagem inicial<textarea name="initial_message" rows="5">{{ old('initial_message', $defaultDepartment?->initial_message) }}</textarea></label>
                        <label class="check-line"><input type="checkbox" name="is_public_entry" value="1" @checked($defaultDepartment?->is_public_entry)> Exibir no menu inicial</label>
                        <label class="check-line"><input type="checkbox" name="show_attendant_name_on_messages" value="1" @checked($defaultDepartment?->show_attendant_name_on_messages)> Mostrar nome do atendente</label>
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
            <aside class="erpro-card"><h3>Progresso persistente</h3><p>Status: <strong>{{ $state->status }}</strong></p><p>Última atividade: {{ optional($state->last_activity_at)->format('d/m/Y H:i') ?: 'agora' }}</p>
                @if($state->last_error)<div class="alert alert-warning">{{ $state->last_error }}</div>@endif
                <p style="color:#64748b;font-size:13px">Alterações futuras em canais, departamentos ou equipe continuam disponíveis nas telas normais e não reiniciam este onboarding.</p></aside>
        </div>
    @endif
</div>
@if($evolutionAllowed)@include('settings.whatsapp-instances.partials.qr-onboarding')@endif
@endsection

@if($metaAllowed)
@push('scripts')
<script>
(() => {
 const button=document.getElementById('metaSignupButton'),status=document.getElementById('metaSignupStatus'); if(!button||!status)return;
 let config,code,signup,busy=false; const say=(m,e=false)=>{status.textContent=m;status.style.color=e?'#b91c1c':'#475569'};
 const sdk=()=>new Promise((ok,no)=>{if(window.FB)return ok();window.fbAsyncInit=ok;const s=document.createElement('script');s.src='https://connect.facebook.net/pt_BR/sdk.js';s.async=true;s.defer=true;s.crossOrigin='anonymous';s.onerror=()=>no(new Error('Não foi possível carregar a janela segura da Meta.'));document.head.appendChild(s)});
 const submit=async()=>{if(busy||!code||!signup?.waba_id||!signup?.phone_number_id)return;busy=true;say('Configurando o webhook…');try{const r=await fetch(@json(route('settings.whatsapp.meta.connect')),{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},credentials:'same-origin',body:JSON.stringify({code,waba_id:String(signup.waba_id),phone_number_id:String(signup.phone_number_id),onboarding_token:config.onboarding_token,return_to:'onboarding'})});const b=await r.json();if(!r.ok)throw new Error(b.message||'A Meta não concluiu a conexão.');window.location.assign(b.redirect_url)}catch(e){say(e.message,true);button.disabled=false;busy=false}};
 window.addEventListener('message',e=>{if(!/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/i.test(e.origin))return;let p=e.data;if(typeof p==='string'){try{p=JSON.parse(p)}catch(_){return}}if(p?.type!=='WA_EMBEDDED_SIGNUP')return;if(p.event==='FINISH'){signup=p.data||{};submit()}else{say('Conexão não concluída. Você pode tentar novamente.',true);button.disabled=false}});
 button.addEventListener('click',async()=>{button.disabled=true;code=null;signup=null;busy=false;say('Abrindo o ambiente seguro da Meta…');try{const r=await fetch(@json(route('settings.whatsapp.meta.configuration')),{headers:{Accept:'application/json'},credentials:'same-origin'});config=await r.json();if(!r.ok)throw new Error(config.message||'Conexão indisponível.');await sdk();FB.init({appId:config.app_id,cookie:true,xfbml:false,version:config.graph_version});FB.login(x=>{code=x?.authResponse?.code||null;if(!code){say('A autorização não foi concedida.',true);button.disabled=false;return}say('Autorização recebida…');submit()},{config_id:config.configuration_id,response_type:'code',override_default_response_type:true,extras:{setup:{},featureType:'',sessionInfoVersion:'3'}})}catch(e){say(e.message,true);button.disabled=false}});
})();
</script>
@endpush
@endif
