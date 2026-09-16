@extends('layouts.painel')
@section('title', 'Canais do WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>Canais do WhatsApp</h1>
        <p>Conecte e acompanhe os números usados no atendimento da sua empresa.</p>
    </div>
</div>

<div class="erpro-card" style="margin-bottom:18px;border-color:#bfdbfe;background:linear-gradient(135deg,#eff6ff,#fff);">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:18px;flex-wrap:wrap;">
        <div style="max-width:720px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><strong style="color:#0f172a;font-size:17px;"><i class="bi bi-whatsapp"></i> Conectar um número</strong><span class="badge-erpro badge-green">Recomendado</span></div>
            <p style="margin:7px 0 0;color:#475569;line-height:1.55;">Você entrará no ambiente seguro da Meta para escolher sua empresa e seu telefone. O FeliTalk não solicitará senhas ou chaves.</p>
            <div id="metaSignupStatus" role="status" style="font-size:13px;color:#475569;margin-top:8px;"></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" id="metaSignupButton" class="btn-primary-erpro"><i class="bi bi-facebook"></i> Conectar com a Meta</button>
            <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal"><i class="bi bi-qr-code"></i> Conectar por QR Code</button>
        </div>
    </div>
</div>

<div id="whatsappInstancesTableBlock" class="erpro-card table-responsive-erpro">
    @if($instances->isEmpty())
        <div style="text-align:center;padding:48px 0;color:#9ca3af;">
            <i class="bi bi-phone" style="font-size:34px;display:block;margin-bottom:12px;opacity:.5;"></i>
            <p style="font-size:14px;color:#64748b;">Você ainda não conectou um número. Use o botão “Começar conexão” acima.</p>
        </div>
    @else
        <table class="table erpro-table js-erpro-datatable" data-datatable-mode="full" data-page-length="10">
            <thead>
                <tr>
                    <th>Canal</th>
                    <th>Número</th>
                    <th>Situação</th>
                    <th>Disponível para atendimento</th>
                    <th class="no-sort" style="width:190px;">Ações</th>
                </tr>
            </thead>
            <tbody>
                @foreach($instances as $instance)
                    <tr>
                        <td>
                            <div style="font-weight:700;color:#111827;">{{ $instance->name }}</div>
                            <div style="font-size:12px;color:#64748b;">{{ $instance->isCloudApiProvider() ? 'Conexão oficial' : 'Conexão pelo celular' }}</div>
                        </td>
                        <td>{{ $instance->phone_number ?: 'Aguardando confirmação' }}</td>
                        <td>
                            <span class="badge-erpro {{ $instance->status === 'connected' ? 'badge-green' : ($instance->status === 'error' ? 'badge-red' : 'badge-gray') }}">
                                {{ ['connected' => 'Conectado', 'pending' => 'Pendente', 'awaiting_pairing' => 'Aguardando celular', 'disconnected' => 'Desconectado', 'error' => 'Precisa de atenção'][$instance->status] ?? 'Em configuração' }}
                            </span>
                        </td>
                        <td>
                            <span class="badge-erpro {{ $instance->is_active ? 'badge-green' : 'badge-gray' }}">
                                {{ $instance->is_active ? 'Sim' : 'Não' }}
                            </span>
                        </td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <a href="{{ route('settings.whatsapp-instances.edit', $instance) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                    <i class="bi bi-chat-square-text"></i> Preferências
                                </a>
                                <form method="POST" action="{{ route('settings.whatsapp-instances.test', $instance) }}">
                                    @csrf
                                    <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                        <i class="bi bi-wifi"></i> Verificar
                                    </button>
                                </form>
                                @if(!$instance->isCloudApiProvider() && $instance->status !== 'connected')
                                    <button type="button" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;" data-bs-toggle="modal" data-bs-target="#whatsappOnboardingModal" data-instance-id="{{ $instance->id }}">
                                        <i class="bi bi-qr-code"></i> Conectar por QR
                                    </button>
                                @endif
                                @if($instance->isCloudApiProvider() && ($instance->settings['cloud_api_connection_mode'] ?? null) === 'embedded_signup')
                                    <form method="POST" action="{{ route('settings.whatsapp-instances.disconnect-meta', $instance) }}" onsubmit="return confirm('Desconectar este número e apagar a credencial salva no FeliTalk?');">
                                        @csrf
                                        <input type="hidden" name="confirmation" value="disconnect">
                                        <button type="submit" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;color:#b91c1c;"><i class="bi bi-x-circle"></i> Desconectar</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div style="margin-top:14px;">
            {{ $instances->links() }}
        </div>
    @endif
</div>
<details class="erpro-card" style="margin-top:14px;">
    <summary style="cursor:pointer;font-weight:700;color:#475569;">Opções para suporte técnico</summary>
    <p style="font-size:13px;color:#64748b;margin:12px 0;">Use somente com orientação da equipe FeliTalk para integrações legadas ou configurações especiais.</p>
    <a href="{{ route('settings.whatsapp-instances.create') }}" class="btn-outline-erpro"><i class="bi bi-sliders"></i> Abrir configuração técnica</a>
</details>

@include('settings.whatsapp-instances.partials.qr-onboarding')
@endsection

@push('scripts')
<script>
(() => {
    const button = document.getElementById('metaSignupButton');
    const status = document.getElementById('metaSignupStatus');
    if (!button || !status) return;

    let publicConfig = null;
    let authorizationCode = null;
    let signupData = null;
    let submitting = false;

    const setStatus = (message, error = false) => {
        status.textContent = message;
        status.style.color = error ? '#b91c1c' : '#475569';
    };

    const loadSdk = () => new Promise((resolve, reject) => {
        if (window.FB) return resolve();
        window.fbAsyncInit = resolve;
        const script = document.createElement('script');
        script.src = 'https://connect.facebook.net/pt_BR/sdk.js';
        script.async = true;
        script.defer = true;
        script.crossOrigin = 'anonymous';
        script.onerror = () => reject(new Error('Não foi possível carregar a janela segura da Meta.'));
        document.head.appendChild(script);
    });

    const submitConnection = async () => {
        if (submitting || !authorizationCode || !signupData?.waba_id || !signupData?.phone_number_id) return;
        submitting = true;
        setStatus('Validando a autorização e configurando o webhook…');
        try {
            const response = await fetch(@json(route('settings.whatsapp.meta.connect')), {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
                credentials: 'same-origin',
                body: JSON.stringify({
                    code: authorizationCode,
                    waba_id: String(signupData.waba_id),
                    phone_number_id: String(signupData.phone_number_id),
                    onboarding_token: publicConfig.onboarding_token
                })
            });
            const body = await response.json();
            if (!response.ok) throw new Error(body.message || 'A Meta não concluiu a conexão.');
            setStatus(body.message);
            window.location.assign(body.redirect_url);
        } catch (error) {
            setStatus(error.message, true);
            button.disabled = false;
            submitting = false;
        }
    };

    window.addEventListener('message', event => {
        if (!/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/i.test(event.origin)) return;
        let payload = event.data;
        if (typeof payload === 'string') {
            try { payload = JSON.parse(payload); } catch (_) { return; }
        }
        if (payload?.type !== 'WA_EMBEDDED_SIGNUP') return;
        if (payload.event === 'FINISH') {
            signupData = payload.data || {};
            submitConnection();
        } else if (payload.event === 'CANCEL') {
            setStatus('Conexão cancelada antes da conclusão.', true);
            button.disabled = false;
        } else if (payload.event === 'ERROR') {
            setStatus('A Meta informou um erro durante a configuração.', true);
            button.disabled = false;
        }
    });

    button.addEventListener('click', async () => {
        button.disabled = true;
        authorizationCode = null;
        signupData = null;
        submitting = false;
        setStatus('Abrindo o ambiente seguro da Meta…');
        try {
            const response = await fetch(@json(route('settings.whatsapp.meta.configuration')), {headers: {'Accept': 'application/json'}, credentials: 'same-origin'});
            publicConfig = await response.json();
            if (!response.ok) throw new Error(publicConfig.message || 'Conexão indisponível.');
            await loadSdk();
            FB.init({appId: publicConfig.app_id, cookie: true, xfbml: false, version: publicConfig.graph_version});
            FB.login(login => {
                authorizationCode = login?.authResponse?.code || null;
                if (!authorizationCode) {
                    setStatus('A autorização não foi concedida. Você pode tentar novamente.', true);
                    button.disabled = false;
                    return;
                }
                setStatus('Autorização recebida. Concluindo os dados do número…');
                submitConnection();
            }, {
                config_id: publicConfig.configuration_id,
                response_type: 'code',
                override_default_response_type: true,
                extras: {setup: {}, featureType: '', sessionInfoVersion: '3'}
            });
        } catch (error) {
            setStatus(error.message, true);
            button.disabled = false;
        }
    });
})();
</script>
@endpush
