@php
    $pagBankConnected = ($paymentSettings['connect_status'] ?? null) === 'connected';
    $pagBankApplicationConfigured = (bool) ($pagBankConnectApplication['configured'] ?? false);
@endphp

<section style="padding:14px;border:1px solid {{ $pagBankConnected ? '#86efac' : '#cbd5e1' }};border-radius:10px;background:{{ $pagBankConnected ? '#f0fdf4' : '#f8fafc' }};margin-bottom:16px;">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
            <strong>Conta recebedora — PagBank Connect</strong>
            <div style="font-size:12px;color:#64748b;margin-top:3px;">
                @if($pagBankConnected)
                    Conta conectada{{ filled($paymentSettings['connect_account_id'] ?? null) ? ' · Conta '.$paymentSettings['connect_account_id'] : '' }}.
                    As cobranças usam o token desta conta e a renovação é automática.
                @elseif($pagBankApplicationConfigured)
                    A aplicação está pronta. Conecte a conta PagBank que receberá as vendas deste departamento.
                @else
                    Registre primeiro a aplicação Connect da plataforma no bloco abaixo.
                @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            @if($pagBankConnected)
                <span style="color:#166534;font-weight:700;font-size:13px;">Conectada</span>
                <form method="POST" action="{{ route('settings.departments.pagbank-connect.disconnect', $department) }}" data-swal-confirm="true" data-swal-title="Desconectar conta PagBank?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-outline-erpro">Desconectar</button>
                </form>
            @elseif($pagBankApplicationConfigured)
                <a href="{{ route('settings.departments.pagbank-connect.redirect', $department) }}" class="btn-primary-erpro">
                    <i class="bi bi-box-arrow-up-right"></i> Conectar conta PagBank
                </a>
            @endif
        </div>
    </div>
</section>

<section style="padding:14px;border:1px solid #bfdbfe;border-radius:10px;background:#eff6ff;margin-bottom:16px;">
    <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap;margin-bottom:12px;">
        <div>
            <strong>Aplicação Connect da plataforma — {{ ucfirst($paymentEnvironment) }}</strong>
            <div style="font-size:12px;color:#64748b;margin-top:3px;">
                Esta aplicação é compartilhada pelos departamentos da organização. O token informado não será exibido novamente.
            </div>
        </div>
        @if($pagBankApplicationConfigured)
            <span style="color:#166534;font-size:12px;font-weight:700;">Configurada · Client ID {{ $pagBankConnectApplication['client_id'] }}</span>
        @endif
    </div>

    @if(!$pagBankApplicationConfigured)
        <form method="POST" action="{{ route('settings.departments.pagbank-connect.application.store', $department) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label-erpro">Nome da aplicação</label>
                    <input name="pagbank_application_name" class="form-control-erpro" required maxlength="80" value="{{ old('pagbank_application_name', config('app.name')) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label-erpro">Site HTTPS</label>
                    <input type="url" name="pagbank_application_site" class="form-control-erpro" required value="{{ old('pagbank_application_site', $department->organization?->settings['website'] ?? config('app.url')) }}">
                </div>
                <div class="col-12">
                    <label class="form-label-erpro">Descrição</label>
                    <input name="pagbank_application_description" class="form-control-erpro" maxlength="255" value="{{ old('pagbank_application_description', 'Plataforma SaaS de atendimento e venda de ingressos e mesas') }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label-erpro">URL pública do logotipo</label>
                    <input type="url" name="pagbank_application_logo" class="form-control-erpro" required placeholder="https://seu-dominio.com/logo.svg" value="{{ old('pagbank_application_logo', rtrim(config('app.url'), '/').'/images/pagbank-connect-logo.svg') }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label-erpro">Token da conta da plataforma</label>
                    <input type="password" name="pagbank_platform_token" class="form-control-erpro" required autocomplete="new-password" placeholder="Token {{ $paymentEnvironment }} do PagBank">
                </div>
                <div class="col-12">
                    <label class="form-label-erpro">Redirect URI cadastrada</label>
                    <input class="form-control-erpro" readonly value="{{ $pagBankConnectApplication['redirect_uri'] }}">
                </div>
                <div class="col-12" style="display:flex;justify-content:flex-end;">
                    <button type="submit" class="btn-primary-erpro">
                        <i class="bi bi-cloud-arrow-up"></i> Registrar aplicação no PagBank e salvar
                    </button>
                </div>
            </div>
        </form>
    @else
        <div style="font-size:13px;color:#334155;">
            Aplicação: <strong>{{ $pagBankConnectApplication['name'] ?: 'PagBank Connect' }}</strong>
            @if(filled($pagBankConnectApplication['account_id'] ?? null))
                · Conta da plataforma: <strong>{{ $pagBankConnectApplication['account_id'] }}</strong>
            @endif
        </div>
    @endif
</section>
