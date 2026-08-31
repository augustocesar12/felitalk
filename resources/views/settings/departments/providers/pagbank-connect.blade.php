@php
    $pagBankApplicationConfigured = (bool) ($pagBankConnectApplication['configured'] ?? false);
@endphp

@if(!$pagBankApplicationConfigured)
<section style="margin:4px 0 18px;">
    <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap;margin-bottom:12px;">
        <div>
            <strong>Registrar aplicação Connect — {{ ucfirst($paymentEnvironment) }}</strong>
            <div style="font-size:12px;color:#64748b;margin-top:3px;">
                Informe o token uma única vez. O sistema solicitará o Client ID e o Client Secret ao PagBank e armazenará as credenciais criptografadas.
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('settings.departments.pagbank-connect.application.store', $department) }}">
            @csrf
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label-erpro">Token da conta da plataforma</label>
                    <input type="password" name="pagbank_platform_token" class="form-control-erpro" autocomplete="new-password" placeholder="{{ filled($paymentSettings['api_key'] ?? null) ? 'Deixe vazio para utilizar o token PagBank já salvo' : 'Token '.ucfirst($paymentEnvironment).' do PagBank' }}">
                    <div style="font-size:12px;color:#64748b;margin-top:4px;">
                        {{ filled($paymentSettings['api_key'] ?? null) ? 'Já existe um token salvo neste departamento. Você pode reutilizá-lo ou informar outro.' : 'O token será enviado somente pelo servidor ao endpoint de criação de aplicação do PagBank.' }}
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label-erpro">Redirect URI cadastrada</label>
                    <input class="form-control-erpro" readonly value="{{ $pagBankConnectApplication['redirect_uri'] }}">
                </div>
                <div class="col-12">
                    <details style="border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;">
                        <summary style="cursor:pointer;font-size:13px;font-weight:600;color:#334155;">Personalizar dados da aplicação (opcional)</summary>
                        <div class="row g-3" style="margin-top:2px;">
                            <div class="col-md-6">
                                <label class="form-label-erpro">Nome da aplicação</label>
                                <input name="pagbank_application_name" class="form-control-erpro" maxlength="80" value="{{ old('pagbank_application_name', config('app.name')) }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label-erpro">Site HTTPS</label>
                                <input type="url" name="pagbank_application_site" class="form-control-erpro" value="{{ old('pagbank_application_site', $department->organization?->settings['website'] ?? config('app.url')) }}">
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">Descrição</label>
                                <input name="pagbank_application_description" class="form-control-erpro" maxlength="255" value="{{ old('pagbank_application_description', 'Plataforma SaaS de atendimento e venda de ingressos e mesas') }}">
                            </div>
                            <div class="col-12">
                                <label class="form-label-erpro">URL pública do logotipo</label>
                                <input type="url" name="pagbank_application_logo" class="form-control-erpro" value="{{ old('pagbank_application_logo', rtrim(config('app.url'), '/').'/images/pagbank-connect-logo.svg') }}">
                            </div>
                        </div>
                    </details>
                </div>
                <div class="col-12" style="display:flex;justify-content:flex-end;">
                    <button type="submit" class="btn-primary-erpro">
                        <i class="bi bi-cloud-arrow-up"></i> Obter Client ID e salvar
                    </button>
                </div>
            </div>
    </form>
</section>
@endif
