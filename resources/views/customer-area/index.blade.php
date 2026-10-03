@extends('layouts.painel')

@section('title', 'Área do Cliente')

@push('styles')
    <link href="{{ asset('css/customer-area.css') }}?v={{ filemtime(public_path('css/customer-area.css')) }}" rel="stylesheet">
@endpush

@section('content')
<div class="container-erpro ft-customer-area">
    <header class="ft-customer-header">
        <div>
            <span class="ft-customer-kicker"><i class="bi bi-person-badge" aria-hidden="true"></i> Relacionamento com a plataforma</span>
            <h1>Área do Cliente</h1>
            <p>Métricas, plano, entitlements e consumo</p>
            <span class="ft-customer-demo-badge"><i class="bi bi-bezier2" aria-hidden="true"></i> Prévia visual · dados demonstrativos</span>
        </div>
        <form method="GET" action="{{ route('customer-area.index') }}" class="ft-customer-period">
            <label for="customer-area-period">Período</label>
            <select id="customer-area-period" name="period" onchange="this.form.submit()">
                @foreach($periods as $value => $label)
                    <option value="{{ $value }}" @selected($selectedPeriod === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </form>
    </header>

    <section class="ft-customer-summary" aria-label="Resumo demonstrativo da conta">
        <article class="ft-customer-summary-card is-plan">
            <div class="ft-customer-card-label"><span>Plano atual</span><i class="bi bi-stars" aria-hidden="true"></i></div>
            <strong>{{ $demoMetrics['summary']['plan']['label'] }}</strong>
            <span class="ft-customer-status is-active"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> {{ $demoMetrics['summary']['plan']['status'] }}</span>
        </article>
        <article class="ft-customer-summary-card">
            <div class="ft-customer-card-label"><span>Mensagens enviadas</span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></div>
            <strong>{{ $demoMetrics['summary']['sent']['value'] }}</strong>
            <small><b>↑ {{ $demoMetrics['summary']['sent']['change'] }}</b> vs. período anterior</small>
        </article>
        <article class="ft-customer-summary-card">
            <div class="ft-customer-card-label"><span>Mensagens recebidas</span><i class="bi bi-arrow-down-left" aria-hidden="true"></i></div>
            <strong>{{ $demoMetrics['summary']['received']['value'] }}</strong>
            <small><b>↑ {{ $demoMetrics['summary']['received']['change'] }}</b> vs. período anterior</small>
        </article>
        @if($hasMetaEntitlement)
            <article class="ft-customer-summary-card is-meta" data-meta-component="cost-summary">
                <div class="ft-customer-card-label"><span>Custos Meta</span><i class="bi bi-meta" aria-hidden="true"></i></div>
                <strong>{{ $demoMetrics['summary']['meta_cost']['value'] }}</strong>
                <small>{{ $demoMetrics['summary']['meta_cost']['caption'] }}</small>
            </article>
        @else
            <article class="ft-customer-summary-card">
                <div class="ft-customer-card-label"><span>Consumo de IA</span><i class="bi bi-cpu" aria-hidden="true"></i></div>
                <strong>{{ $demoMetrics['summary']['ai_consumption']['value'] }}</strong>
                <small>{{ $demoMetrics['summary']['ai_consumption']['caption'] }}</small>
            </article>
        @endif
    </section>

    <section class="ft-customer-content-grid">
        <article class="ft-customer-panel ft-customer-limits" aria-labelledby="limits-title">
            <div class="ft-customer-panel-heading">
                <div><span>PLANO</span><h2 id="limits-title">Entitlements e Limites</h2><p>Acompanhe o uso dos recursos do seu plano.</p></div>
                <i class="bi bi-sliders2" aria-hidden="true"></i>
            </div>
            <div class="ft-customer-limit-list">
                @foreach($demoMetrics['limits'] as $limit)
                    <div class="ft-customer-limit-row">
                        <span class="ft-customer-limit-icon"><i class="bi {{ $limit['icon'] }}" aria-hidden="true"></i></span>
                        <div class="ft-customer-limit-main">
                            <div><strong>{{ $limit['name'] }}</strong><span>{{ $limit['usage'] }}</span></div>
                            <div class="ft-customer-progress" role="progressbar" aria-label="{{ $limit['name'] }}" aria-valuenow="{{ $limit['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                                <span class="is-{{ $limit['state'] }}" style="width: {{ $limit['percent'] }}%"></span>
                            </div>
                        </div>
                        <b>{{ $limit['percent'] }}%</b>
                    </div>
                @endforeach
            </div>
        </article>

        <article class="ft-customer-panel ft-customer-message-chart" aria-labelledby="message-chart-title">
            <div class="ft-customer-panel-heading">
                <div><span>VOLUME</span><h2 id="message-chart-title">Mensagens — últimos 30 dias</h2><p>Série demonstrativa para validação do layout.</p></div>
                <div class="ft-customer-legend"><span><i class="is-sent"></i> Enviadas</span><span><i class="is-received"></i> Recebidas</span></div>
            </div>
            <div class="ft-customer-chart" role="img" aria-label="Gráfico demonstrativo de mensagens enviadas e recebidas">
                @foreach($demoMetrics['message_chart']['points'] as $point)
                    <div class="ft-customer-chart-column" title="Dia {{ $point['label'] }}: {{ $point['sent'] }} enviadas e {{ $point['received'] }} recebidas">
                        <div class="ft-customer-chart-bars">
                            <span class="is-sent" style="height: {{ round($point['sent'] / $demoMetrics['message_chart']['max'] * 100) }}%"></span>
                            <span class="is-received" style="height: {{ round($point['received'] / $demoMetrics['message_chart']['max'] * 100) }}%"></span>
                        </div>
                        <small>{{ $point['label'] }}</small>
                    </div>
                @endforeach
            </div>
        </article>
    </section>

    <section class="ft-customer-cost-grid" aria-label="Custos demonstrativos">
        <article class="ft-customer-panel ft-customer-cost-card">
            <div class="ft-customer-panel-heading">
                <div><span>CONSUMO</span><h2>Custos de IA</h2><p>Resumo demonstrativo do mês</p></div>
                <span class="ft-customer-panel-symbol"><i class="bi bi-cpu" aria-hidden="true"></i></span>
            </div>
            <strong class="ft-customer-cost-total">{{ $demoMetrics['ai_costs']['total'] }}</strong>
            <div class="ft-customer-breakdown">
                @foreach($demoMetrics['ai_costs']['items'] as $item)
                    <div><span>{{ $item['label'] }}</span><strong>{{ $item['value'] }}</strong></div>
                @endforeach
            </div>
        </article>

        @if($hasMetaEntitlement)
            <article class="ft-customer-panel ft-customer-meta-card" data-meta-component="classification">
                <div class="ft-customer-panel-heading">
                    <div><span>META</span><h2>Classificação das mensagens</h2><p>Distribuição demonstrativa do período</p></div>
                    <i class="bi bi-meta" aria-hidden="true"></i>
                </div>
                <div class="ft-customer-meta-layout">
                    <div class="ft-customer-donut" role="img" aria-label="Utilidade 44%, Marketing 30%, Autenticação 16%, Serviço 10%"><span>100%<small>mensagens</small></span></div>
                    <div class="ft-customer-meta-legend">
                        @foreach($demoMetrics['meta_costs']['items'] as $index => $item)
                            <div><i class="is-meta-{{ $index + 1 }}"></i><span>{{ $item['label'] }}</span><strong>{{ $item['percent'] }}%</strong></div>
                        @endforeach
                    </div>
                </div>
            </article>

            <article class="ft-customer-panel ft-customer-cost-card" data-meta-component="cost-detail">
                <div class="ft-customer-panel-heading">
                    <div><span>CONSUMO META</span><h2>Custos Meta</h2><p>Separado dos custos de IA</p></div>
                    <span class="ft-customer-panel-symbol"><i class="bi bi-wallet2" aria-hidden="true"></i></span>
                </div>
                <strong class="ft-customer-cost-total">{{ $demoMetrics['meta_costs']['total'] }}</strong>
                <div class="ft-customer-breakdown">
                    @foreach($demoMetrics['meta_costs']['items'] as $item)
                        <div><span>{{ $item['label'] }}</span><strong>{{ $item['value'] }}</strong></div>
                    @endforeach
                </div>
            </article>
        @endif
    </section>

    <section class="ft-customer-bottom-grid">
        <article class="ft-customer-panel ft-customer-portal">
            <span class="ft-customer-portal-icon"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></span>
            <div><span>ERPRO</span><h2>Portal do Cliente</h2><p>Acesso rápido para contrato, faturamento e métricas detalhadas no ERPRO.</p></div>
            <button type="button" class="btn-primary-erpro" disabled title="Disponível em uma próxima fase"><i class="bi bi-lock" aria-hidden="true"></i> Abrir área do cliente no ERPRO</button>
        </article>

        <article class="ft-customer-panel ft-customer-activities">
            <div class="ft-customer-panel-heading"><div><span>ACOMPANHAMENTO</span><h2>Status e atividades recentes</h2></div><i class="bi bi-activity" aria-hidden="true"></i></div>
            <div class="ft-customer-activity"><i class="bi bi-check-circle-fill is-ok" aria-hidden="true"></i><div><strong>Plano ativo</strong><small>Status demonstrativo da interface</small></div><span>Agora</span></div>
            @if($hasMetaEntitlement)
                <div class="ft-customer-activity" data-meta-component="status"><i class="bi bi-check-circle-fill is-ok" aria-hidden="true"></i><div><strong>Webhook Meta OK</strong><small>Status demonstrativo</small></div><span>Hoje</span></div>
            @endif
            <div class="ft-customer-activity"><i class="bi bi-camera-video is-soon" aria-hidden="true"></i><div><strong>FeliMeet disponível em breve</strong><small>Integração prevista para uma próxima fase</small></div><span>Em breve</span></div>
        </article>
    </section>
</div>
@endsection
