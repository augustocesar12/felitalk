@extends('layouts.platform')

@section('title', 'Cobrança e assinaturas')
@section('description', 'Configure o recebimento da mensalidade da plataforma, os planos e o ciclo financeiro de cada empresa.')

@section('content')
    @if(session('payment_link'))
        <section class="notice">
            Cobrança pronta. <a href="{{ session('payment_link') }}" target="_blank" rel="noopener">Abrir página de pagamento</a>
        </section>
    @endif

    <section class="panel">
        <h2>Gateway de cobrança da plataforma</h2>
        <p>Esta conta recebe as assinaturas do FeliTalk. Ela é independente das contas de pagamento configuradas pelos clientes para as próprias vendas.</p>
        <form method="POST" action="{{ route('platform.billing.settings') }}" class="stack-form">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <label>Processamento
                    <select name="provider" id="platform-billing-provider">
                        <option value="asaas" @selected(($setting?->provider ?? 'asaas') === 'asaas')>Asaas — recomendado</option>
                        <option value="pagbank" @selected($setting?->provider === 'pagbank')>PagBank — legado</option>
                    </select>
                    <small class="field-hint">O cliente recebe apenas a forma de pagamento; o nome técnico fica restrito ao Super Admin.</small>
                </label>
                <label>Ambiente
                    <select name="environment" id="platform-billing-environment">
                        <option value="sandbox" @selected(($setting?->environment ?? 'sandbox') === 'sandbox')>Sandbox — testes</option>
                        <option value="production" @selected($setting?->environment === 'production')>Produção — cobrança real</option>
                    </select>
                    <small class="field-hint">Comece no Sandbox e só mude após homologar emissão e webhook.</small>
                </label>
                <label>Base URL
                    <input type="url" id="platform-billing-base-url" name="base_url" value="{{ old('base_url', $setting?->base_url ?? config('services.asaas.sandbox_base_url')) }}" required
                        data-asaas-sandbox="{{ config('services.asaas.sandbox_base_url') }}" data-asaas-production="{{ config('services.asaas.base_url') }}"
                        data-pagbank-sandbox="{{ config('services.pagbank.sandbox_base_url') }}" data-pagbank-production="{{ config('services.pagbank.base_url') }}">
                    <small class="field-hint">A URL é validada contra o provedor e o ambiente, evitando destinos arbitrários.</small>
                </label>
                <label class="check-line"><input type="checkbox" name="is_active" value="1" @checked($setting?->is_active)> Gateway ativo</label>
            </div>
            <label>Token da conta da plataforma
                <input type="password" name="api_token" autocomplete="new-password" placeholder="Vazio mantém o token atual">
                <small class="field-hint">É criptografado no banco e nunca reaparece na tela.</small>
            </label>
            <label>Segredo do webhook
                <input type="password" name="webhook_secret" minlength="32" autocomplete="new-password" placeholder="Vazio mantém o segredo atual">
                <small class="field-hint">Use ao menos 32 caracteres aleatórios. No Asaas ele é enviado no cabeçalho de autenticação do webhook.</small>
            </label>
            <button type="submit">Salvar gateway</button>
        </form>
        @if($setting?->is_active && $setting?->provider === 'asaas')
            <form method="POST" action="{{ route('platform.billing.webhook') }}" style="margin-top:12px">
                @csrf
                <button type="submit">Ativar confirmação automática no Asaas</button>
                <small class="field-hint">Cadastra {{ route('webhooks.platform-billing.asaas') }} diretamente na conta.</small>
            </form>
        @endif
    </section>

    <div class="split">
        <section class="panel">
            <h2>Novo plano faturável</h2>
            <form method="POST" action="{{ route('platform.billing.plans.store') }}" class="stack-form">
                @csrf
                <label>Nome<input name="name" required></label>
                <label>Identificador (slug)<input name="slug" placeholder="automation" required><small class="field-hint">Nome técnico estável, sem espaços.</small></label>
                <label>Valor em reais<input type="number" step="0.01" min="1" name="amount" required></label>
                <label>Periodicidade<select name="interval"><option value="monthly">Mensal</option><option value="yearly">Anual</option></select></label>
                <label>Recursos<input name="features" placeholder="conversations,automation_advanced"><small class="field-hint">Chaves separadas por vírgula.</small></label>
                <label>Limites<input name="limits" placeholder="users:15,channels:3,automation_events:10000"><small class="field-hint">Use chave:valor, separados por vírgula.</small></label>
                <label class="check-line"><input type="checkbox" name="is_active" value="1" checked> Disponível para contratação</label>
                <button type="submit">Criar plano</button>
            </form>
        </section>
        <section class="panel">
            <h2>Vincular assinatura</h2>
            <form method="POST" action="{{ route('platform.billing.subscriptions.store') }}" class="stack-form">
                @csrf
                <label>Empresa
                    <select name="organization_id">@foreach($organizations as $org)<option value="{{ $org->id }}">{{ $org->name }}</option>@endforeach</select>
                </label>
                <label>Plano
                    <select name="billing_plan_id">@foreach($plans->where('is_active', true) as $plan)<option value="{{ $plan->id }}">{{ $plan->name }} · R$ {{ number_format($plan->amount / 100, 2, ',', '.') }}</option>@endforeach</select>
                </label>
                <label class="check-line"><input type="checkbox" name="auto_renew" value="1" checked> Gerar cobrança de renovação automaticamente</label>
                <button type="submit">Vincular assinatura</button>
            </form>
        <p class="field-hint">Vincular não cobra. A primeira cobrança só nasce ao clicar em “Gerar cobrança”.</p>
        </section>
    </div>

    <section class="panel">
        <h2>Planos configurados</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Plano</th><th>Preço</th><th>Recursos e limites</th><th>Estado</th><th>Ajustar</th></tr></thead>
                <tbody>
                @foreach($plans as $plan)
                    <tr>
                        <td><strong>{{ $plan->name }}</strong><small>{{ $plan->slug }} · {{ $plan->interval === 'yearly' ? 'anual' : 'mensal' }}</small></td>
                        <td>R$ {{ number_format($plan->amount / 100, 2, ',', '.') }}</td>
                        <td><small>{{ implode(', ', $plan->features ?? []) ?: 'Sem recursos extras' }}<br>{{ collect($plan->limits ?? [])->map(fn($value, $key) => "$key:$value")->implode(', ') ?: 'Sem limites cadastrados' }}</small></td>
                        <td><span class="badge {{ $plan->is_active ? '' : 'warn' }}">{{ $plan->is_active ? 'ativo' : 'inativo' }}</span></td>
                        <td>
                            <details>
                                <summary>Editar</summary>
                                <form method="POST" action="{{ route('platform.billing.plans.update', $plan) }}" class="stack-form">
                                    @csrf @method('PUT')
                                    <label>Nome<input name="name" value="{{ $plan->name }}" required></label>
                                    <label>Slug<input name="slug" value="{{ $plan->slug }}" required></label>
                                    <label>Valor (R$)<input type="number" step="0.01" min="1" name="amount" value="{{ number_format($plan->amount / 100, 2, '.', '') }}" required></label>
                                    <label>Periodicidade<select name="interval"><option value="monthly" @selected($plan->interval === 'monthly')>Mensal</option><option value="yearly" @selected($plan->interval === 'yearly')>Anual</option></select></label>
                                    <label>Recursos<input name="features" value="{{ implode(',', $plan->features ?? []) }}"></label>
                                    <label>Limites<input name="limits" value="{{ collect($plan->limits ?? [])->map(fn($value, $key) => "$key:$value")->implode(',') }}"></label>
                                    <label class="check-line"><input type="checkbox" name="is_active" value="1" @checked($plan->is_active)> Ativo</label>
                                    <button type="submit">Salvar plano</button>
                                </form>
                            </details>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h2>Assinaturas e faturas</h2>
        <p class="field-hint">A confirmação chega pelo webhook. Após o vencimento há 7 dias de carência; depois a assinatura muda para suspensa.</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Empresa</th><th>Assinatura</th><th>Vigência</th><th>Últimas faturas</th><th>Cobrar</th><th>Ajustar</th></tr></thead>
                <tbody>
                @forelse($subscriptions as $subscription)
                    <tr>
                        <td>{{ $subscription->organization->name }}<small>{{ $subscription->organization->document ?: 'CPF/CNPJ pendente' }}</small></td>
                        <td>{{ $subscription->plan->name }}<small>R$ {{ number_format($subscription->plan->amount / 100, 2, ',', '.') }} · {{ $subscription->status }}</small></td>
                        <td>{{ $subscription->current_period_end?->format('d/m/Y') ?? 'Não iniciada' }}@if($subscription->grace_until)<small>Carência até {{ $subscription->grace_until->format('d/m/Y') }}</small>@endif</td>
                        <td>
                            @forelse($subscription->invoices as $invoice)
                                <a class="badge neutral" target="_blank" rel="noopener" href="{{ URL::temporarySignedRoute('billing.pay', now()->addDays(10), ['invoice' => $invoice]) }}">{{ $invoice->number }} · {{ $invoice->status }}</a>
                            @empty
                                Nenhuma
                            @endforelse
                        </td>
                        <td><form method="POST" action="{{ route('platform.billing.invoices.issue', $subscription) }}">@csrf<button type="submit">Gerar cobrança</button></form></td>
                        <td>
                            <details>
                                <summary>Editar</summary>
                                <form method="POST" action="{{ route('platform.billing.subscriptions.update', $subscription) }}" class="stack-form">
                                    @csrf @method('PUT')
                                    <label>Plano<select name="billing_plan_id">@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected($plan->id === $subscription->billing_plan_id)>{{ $plan->name }}</option>@endforeach</select></label>
                                    <label>Situação<select name="status">@foreach(['pending' => 'Pendente', 'active' => 'Ativa', 'past_due' => 'Em atraso', 'suspended' => 'Suspensa', 'canceled' => 'Cancelada'] as $value => $label)<option value="{{ $value }}" @selected($subscription->status === $value)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="check-line"><input type="checkbox" name="auto_renew" value="1" @checked($subscription->auto_renew)> Renovação automática</label>
                                    <button type="submit">Salvar assinatura</button>
                                </form>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">Nenhuma assinatura cadastrada.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <script>
        (() => {
            const provider = document.getElementById('platform-billing-provider');
            const environment = document.getElementById('platform-billing-environment');
            const baseUrl = document.getElementById('platform-billing-base-url');
            if (!provider || !environment || !baseUrl) return;
            const syncBaseUrl = () => {
                const key = `${provider.value}${environment.value === 'production' ? 'Production' : 'Sandbox'}`;
                baseUrl.value = baseUrl.dataset[key] || baseUrl.value;
            };
            provider.addEventListener('change', syncBaseUrl);
            environment.addEventListener('change', syncBaseUrl);
        })();
    </script>
@endsection
