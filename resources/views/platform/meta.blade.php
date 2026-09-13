@extends('layouts.platform')

@section('title', 'Meta WhatsApp')
@section('description', 'Credenciais globais do aplicativo e ativação do cadastro incorporado para todos os clientes.')

@section('content')
<section class="panel">
    <h2>Aplicativo da plataforma</h2>
    <p>Estes dados pertencem à ERPro. O cliente apenas autoriza o acesso em uma janela oficial da Meta e nunca informa tokens ao FeliTalk.</p>
    <form method="POST" action="{{ route('platform.meta.update') }}" class="stack-form">
        @csrf @method('PUT')
        <div class="form-grid">
            <label>App ID
                <input name="app_id" inputmode="numeric" value="{{ old('app_id', $setting?->app_id) }}" required>
                <small class="field-hint">Identificador do aplicativo Business criado em developers.facebook.com.</small>
            </label>
            <label>Configuration ID
                <input name="configuration_id" inputmode="numeric" value="{{ old('configuration_id', $setting?->configuration_id) }}" required>
                <small class="field-hint">Configuração do Facebook Login for Business criada para WhatsApp Embedded Signup.</small>
            </label>
            <label>Business Portfolio ID
                <input name="business_id" inputmode="numeric" value="{{ old('business_id', $setting?->business_id) }}">
                <small class="field-hint">Portfólio empresarial verificado da ERPro; mantenha vazio somente durante desenvolvimento.</small>
            </label>
            <label>Versão da Graph API
                <input name="graph_version" value="{{ old('graph_version', $setting?->graph_version ?? 'v23.0') }}" placeholder="v23.0" required>
                <small class="field-hint">Escolha a versão habilitada no painel do aplicativo e planeje a atualização antes do fim do suporte.</small>
            </label>
        </div>
        <label>App Secret
            <input type="password" name="app_secret" autocomplete="new-password" placeholder="{{ $setting ? 'Vazio mantém o segredo atual' : 'Obrigatório na primeira configuração' }}">
            <small class="field-hint">Criptografado no banco. Nunca é enviado ao navegador do cliente, ao n8n ou aos logs.</small>
        </label>
        <label>System User Token <span class="badge warn">opcional</span>
            <input type="password" name="system_user_token" autocomplete="new-password" placeholder="Vazio mantém o token atual">
            <small class="field-hint">Reserve para operações administrativas aprovadas pela Meta. O onboarding normal usa a autorização de cada empresa.</small>
        </label>
        <label class="check-line"><input type="checkbox" name="is_active" value="1" @checked($setting?->is_active)> Liberar “Conectar com a Meta” para os clientes</label>
        <button type="submit">Salvar configuração</button>
    </form>
</section>

<div class="split">
    <section class="panel">
        <h2>Webhook da Meta</h2>
        <label>Callback URL
            <input value="{{ route('webhooks.whatsapp-cloud-api') }}" readonly>
            <small class="field-hint">Cadastre esta URL no produto WhatsApp do aplicativo.</small>
        </label>
        <label>Verify Token
            <input value="{{ $setting?->verify_token ?? 'Será gerado ao salvar pela primeira vez' }}" readonly>
            <small class="field-hint">Copie exatamente este valor para a verificação do webhook na Meta.</small>
        </label>
        <p class="field-hint">Assine o campo <strong>messages</strong>. Um único webhook atende todos os clientes e o FeliTalk identifica a empresa pelo Phone Number ID.</p>
    </section>
    <section class="panel">
        <h2>Diagnóstico</h2>
        <p><span class="badge {{ $setting?->is_active ? '' : 'warn' }}">{{ $setting?->is_active ? 'cadastro liberado' : 'cadastro bloqueado' }}</span></p>
        <p class="field-hint">Último teste: {{ $setting?->last_tested_at?->format('d/m/Y H:i') ?? 'ainda não executado' }}<br>{{ $setting?->last_test_message }}</p>
        <form method="POST" action="{{ route('platform.meta.test') }}">@csrf<button type="submit" {{ $setting ? '' : 'disabled' }}>Testar credenciais</button></form>
    </section>
</div>

<section class="panel">
    <h2>Número da plataforma para validação técnica</h2>
    <p>Cadastre manualmente o número da própria ERPro na Cloud API para concluir os testes e a validação como Tech Provider. Este número não será vinculado a uma empresa cliente.</p>

    @if($setting?->platform_phone_registered_at)
        <p>
            <span class="badge">registrado</span>
            <strong>{{ $setting->platform_verified_name ?: 'Número da plataforma' }}</strong>
            · {{ $setting->platform_phone_number ?: 'telefone não retornado' }}
            · {{ $setting->platform_phone_registered_at->format('d/m/Y H:i') }}
        </p>
        <p class="field-hint">
            WABA final {{ substr((string) $setting->platform_waba_id, -4) }} · Phone Number ID final {{ substr((string) $setting->platform_phone_number_id, -4) }}
            · verificação {{ $setting->platform_code_verification_status ?: 'não informada' }}
            · qualidade {{ $setting->platform_quality_rating ?: 'não informada' }}.
        </p>
    @elseif($setting?->platform_phone_last_message)
        <p><span class="badge warn">{{ $setting->platform_phone_last_status === 'failed' ? 'falha no cadastro' : 'pendente' }}</span></p>
        <p class="field-hint">{{ $setting->platform_phone_last_message }}</p>
    @endif

    <h3>1. Solicitar código de confirmação</h3>
    <form method="POST" action="{{ route('platform.meta.platform-phone.request-code') }}" class="stack-form">
        @csrf
        <div class="form-grid">
            <label>WABA ID
                <input name="waba_id" inputmode="numeric" value="{{ old('waba_id', $setting?->platform_waba_id) }}" placeholder="123456789012345" required>
                <small class="field-hint">Conta WhatsApp Business pertencente ao Business Portfolio configurado acima.</small>
            </label>
            <label>Phone Number ID
                <input name="phone_number_id" inputmode="numeric" value="{{ old('phone_number_id', $setting?->platform_phone_number_id) }}" placeholder="123456789012345" required>
                <small class="field-hint">Identificador do número já adicionado no WhatsApp Manager.</small>
            </label>
            <label>Receber código por
                <select name="code_method" required>
                    <option value="SMS" @selected(old('code_method', 'SMS') === 'SMS')>SMS</option>
                    <option value="VOICE" @selected(old('code_method') === 'VOICE')>Ligação de voz</option>
                </select>
            </label>
        </div>
        <button type="submit" {{ $setting && filled($setting->system_user_token) ? '' : 'disabled' }}>Solicitar código pela Meta</button>
    </form>

    <h3>2. Confirmar e registrar na Cloud API</h3>
    <form method="POST" action="{{ route('platform.meta.platform-phone.register') }}" class="stack-form">
        @csrf
        <div class="form-grid">
            <label>WABA ID
                <input name="waba_id" inputmode="numeric" value="{{ old('waba_id', $setting?->platform_waba_id) }}" placeholder="123456789012345" required>
            </label>
            <label>Phone Number ID
                <input name="phone_number_id" inputmode="numeric" value="{{ old('phone_number_id', $setting?->platform_phone_number_id) }}" placeholder="123456789012345" required>
            </label>
            <label>Código recebido
                <input name="verification_code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" placeholder="6 dígitos">
                <small class="field-hint">Pode ficar vazio se o telefone já aparece como verificado na Meta.</small>
            </label>
            <label>PIN de verificação em duas etapas
                <input type="password" name="two_step_pin" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="new-password" placeholder="6 dígitos" required>
                <small class="field-hint">Defina um PIN novo de 6 dígitos. Ele será criptografado e pode ser solicitado novamente pela Meta.</small>
            </label>
        </div>
        <p class="field-hint">O cadastro confirma que a WABA pertence ao portfólio, valida o código recebido, registra o número na Cloud API e assina o webhook do aplicativo.</p>
        <button type="submit" {{ $setting && filled($setting->system_user_token) ? '' : 'disabled' }}>Cadastrar e validar número na Meta</button>
        @if(!$setting || blank($setting->system_user_token))
            <small class="field-hint">Salve primeiro um System User Token com as permissões <code>whatsapp_business_management</code>, <code>whatsapp_business_messaging</code> e, para validar o portfólio, <code>business_management</code>.</small>
        @endif
    </form>
</section>

<section class="panel">
    <h2>Checklist antes de liberar</h2>
    <ol>
        <li>Empresa ERPro verificada e aplicativo do tipo Business em modo Live.</li>
        <li>Facebook Login for Business com a configuração de Embedded Signup.</li>
        <li>Domínio <strong>{{ request()->getHost() }}</strong> e URLs OAuth HTTPS autorizados.</li>
        <li>App Review e acesso avançado às permissões de WhatsApp e gestão empresarial.</li>
        <li>Webhook validado, campo <strong>messages</strong> assinado e credenciais testadas nesta tela.</li>
    </ol>
</section>
@endsection
