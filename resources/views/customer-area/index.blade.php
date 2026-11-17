@extends('layouts.painel')

@section('title', 'Área do Cliente')

@push('styles')
    <link href="{{ asset('css/customer-area.css') }}?v={{ filemtime(public_path('css/customer-area.css')) }}" rel="stylesheet">
@endpush

@section('content')
@php
    $formatBytes = static function (int $bytes): string {
        if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2, ',', '.').' GB';
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.').' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 1, ',', '.').' KB';
        return number_format($bytes, 0, ',', '.').' B';
    };
    $limitDefinitions = [
        'agents' => ['label' => 'Atendentes', 'icon' => 'bi-people'],
        'departments' => ['label' => 'Departamentos', 'icon' => 'bi-diagram-3'],
        'channels' => ['label' => 'Canais', 'icon' => 'bi-broadcast-pin'],
        'storage' => ['label' => 'Armazenamento', 'icon' => 'bi-cloud'],
    ];
    $formatLimitValue = static fn (array $row, mixed $value): string => $row['unit'] === 'bytes'
        ? $formatBytes((int) $value)
        : number_format((int) $value, 0, ',', '.');
@endphp
<div class="container-erpro ft-customer-area">
    <header class="ft-customer-header">
        <div>
            <span class="ft-customer-kicker"><i class="bi bi-person-badge" aria-hidden="true"></i> Relacionamento com a plataforma</span>
            <h1>Área do Cliente</h1>
            <p>Métricas locais de uso e consumo</p>
            <span class="ft-customer-demo-badge is-live"><i class="bi bi-database-check" aria-hidden="true"></i> Dados locais do FeliTalk</span>
        </div>
        <form method="GET" action="{{ route('customer-area.index') }}" class="ft-customer-period">
            <label for="customer-area-period">Período de mensagens e IA</label>
            <select id="customer-area-period" name="period" onchange="this.form.submit()">
                @foreach($periods as $value => $label)
                    <option value="{{ $value }}" @selected($selectedPeriod === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </form>
    </header>

    @if($openInvoiceCount > 0)
        <div class="ft-customer-billing-alert" role="status">
            <i class="bi bi-receipt" aria-hidden="true"></i>
            <div><strong>{{ $openInvoiceCount }} {{ $openInvoiceCount === 1 ? 'cobrança disponível' : 'cobranças disponíveis' }}</strong><span>Confira os valores e vencimentos das cobranças geradas para sua organização.</span></div>
            <a href="#cobrancas">Ver cobranças</a>
        </div>
    @endif

    <section id="cobrancas" class="ft-customer-panel ft-customer-billing" aria-labelledby="customer-billing-title">
        <div class="ft-customer-panel-heading"><div><span>FINANCEIRO</span><h2 id="customer-billing-title">Cobranças geradas</h2><p>Somente cobranças já emitidas para sua organização.</p></div><i class="bi bi-receipt" aria-hidden="true"></i></div>
        @forelse($billing['charges'] as $charge)
            <div class="ft-customer-invoice">
                <div><strong>{{ $charge['number'] }}</strong><small>{{ $charge['description'] }} · Vencimento {{ $charge['due_date'] ? \Illuminate\Support\Carbon::parse($charge['due_date'])->format('d/m/Y') : 'não informado' }} · {{ match($charge['status']) { 'paid' => 'Paga', 'pending' => 'Aguardando pagamento', 'overdue' => 'Vencida', 'canceled' => 'Cancelada', 'refunded' => 'Estornada', default => 'Status não informado' } }}</small></div>
                <strong>R$ {{ number_format($charge['amount_cents'] / 100, 2, ',', '.') }}</strong>
                @if($charge['payment_url'])<a href="{{ $charge['payment_url'] }}" target="_blank" rel="noopener noreferrer">{{ $charge['status'] === 'paid' ? 'Ver pagamento' : 'Ver cobrança' }}</a>@endif
            </div>
        @empty
            <p class="ft-customer-empty is-compact">{{ $billing['available'] ? 'Nenhuma cobrança gerada até o momento.' : 'Cobranças ainda não sincronizadas com o ERPRO.' }}</p>
        @endforelse
    </section>

    <section class="ft-customer-summary" aria-label="Resumo de uso da conta">
        <article class="ft-customer-summary-card is-plan">
            <div class="ft-customer-card-label"><span>Plano atual</span><i class="bi bi-stars" aria-hidden="true"></i></div>
            <strong>{{ data_get($commercial, 'plan.name') ?: 'Não sincronizado' }}</strong>
            @if(data_get($commercial, 'plan'))
                <span class="ft-customer-status is-active"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ data_get($commercial, 'plan.status') === 'active' ? 'Plano ativo' : 'Status: '.(data_get($commercial, 'plan.status') ?: 'não informado') }}</span>
                @if($commercial['stale'])<small class="ft-customer-stale"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Dados comerciais podem estar desatualizados.</small>@endif
            @else
                <span class="ft-customer-status"><i class="bi bi-info-circle" aria-hidden="true"></i> Contrato comercial indisponível</span>
            @endif
        </article>
        <article class="ft-customer-summary-card">
            <div class="ft-customer-card-label"><span>Mensagens enviadas</span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></div>
            <strong>{{ number_format($messageMetrics['sent'], 0, ',', '.') }}</strong>
            <small>{{ $period['label'] }}</small>
        </article>
        <article class="ft-customer-summary-card">
            <div class="ft-customer-card-label"><span>Mensagens recebidas</span><i class="bi bi-arrow-down-left" aria-hidden="true"></i></div>
            <strong>{{ number_format($messageMetrics['received'], 0, ',', '.') }}</strong>
            <small>{{ $period['label'] }}</small>
        </article>
        <article class="ft-customer-summary-card">
            <div class="ft-customer-card-label"><span>Custo estimado de IA</span><i class="bi bi-cpu" aria-hidden="true"></i></div>
            <strong>USD {{ number_format($aiUsage['estimated_cost_usd'], 6, ',', '.') }}</strong>
            <small>{{ number_format($aiUsage['calls'], 0, ',', '.') }} chamadas no período</small>
        </article>
    </section>

    <section class="ft-customer-content-grid">
        <article class="ft-customer-panel ft-customer-limits" aria-labelledby="usage-title">
            <div class="ft-customer-panel-heading">
                <div><span>CONTRATO E USO</span><h2 id="usage-title">Entitlements e limites</h2><p>Uso local real comparado ao limite efetivo do ERPRO.</p></div>
                <i class="bi bi-sliders2" aria-hidden="true"></i>
            </div>
            <div class="ft-customer-limit-list">
                @foreach($limitDefinitions as $key => $definition)
                    @php $row = $commercial['limits'][$key] ?? ['used' => 0, 'limit' => null, 'unit' => null, 'unlimited' => false, 'percentage' => null, 'source' => null, 'details' => []]; @endphp
                    <div class="ft-customer-limit-row {{ $row['source'] ? '' : 'is-snapshot' }}">
                        <span class="ft-customer-limit-icon"><i class="bi {{ $definition['icon'] }}" aria-hidden="true"></i></span>
                        <div class="ft-customer-limit-main">
                            <div>
                                <strong>{{ $definition['label'] }}</strong>
                                <span>
                                    {{ $formatLimitValue($row, $row['used']) }}
                                    @if($row['unlimited']) / ∞
                                    @elseif($row['limit'] !== null) / {{ $formatLimitValue($row, $row['limit']) }}
                                    @else utilizados
                                    @endif
                                </span>
                            </div>
                            @if($row['percentage'] !== null)
                                <div class="ft-customer-progress" role="progressbar" aria-label="Uso de {{ mb_strtolower($definition['label']) }}" aria-valuenow="{{ $row['percentage'] }}" aria-valuemin="0" aria-valuemax="100"><span style="width: {{ $row['percentage'] }}%"></span></div>
                            @endif
                            @if($row['unlimited'])
                                <small>Limite comercial ilimitado</small>
                            @elseif(!$row['source'])
                                <small>Limite comercial não sincronizado</small>
                            @elseif($key === 'channels')
                                <small>{{ $row['details']['connected'] }} conectados · {{ $row['details']['attention'] }} requerem atenção</small>
                            @else
                                <small>Limite efetivo do contrato comercial</small>
                            @endif
                        </div>
                        @if($row['source'])<b>{{ $row['unlimited'] ? 'Ilimitado' : $row['percentage'].'%' }}</b>@endif
                    </div>
                @endforeach
            </div>
        </article>

        <article class="ft-customer-panel ft-customer-message-chart" aria-labelledby="message-chart-title">
            <div class="ft-customer-panel-heading">
                <div><span>VOLUME</span><h2 id="message-chart-title">Mensagens — {{ mb_strtolower($period['label']) }}</h2><p>{{ number_format($messageMetrics['total'], 0, ',', '.') }} mensagens no período.</p></div>
                <div class="ft-customer-legend"><span><i class="is-sent"></i> Enviadas</span><span><i class="is-received"></i> Recebidas</span></div>
            </div>
            <div class="ft-customer-chart" style="--chart-points: {{ max(1, count($messageMetrics['points'])) }}" role="img" aria-label="Série diária real de mensagens enviadas e recebidas">
                @forelse($messageMetrics['points'] as $point)
                    <div class="ft-customer-chart-column" title="{{ $point['label'] }}: {{ $point['sent'] }} enviadas e {{ $point['received'] }} recebidas">
                        <div class="ft-customer-chart-bars">
                            <span class="is-sent" style="height: {{ round($point['sent'] / $messageMetrics['max'] * 100) }}%"></span>
                            <span class="is-received" style="height: {{ round($point['received'] / $messageMetrics['max'] * 100) }}%"></span>
                        </div>
                        <small>{{ $point['label'] }}</small>
                    </div>
                @empty
                    <div class="ft-customer-empty">Nenhuma mensagem no período.</div>
                @endforelse
            </div>
        </article>
    </section>

    <section class="ft-customer-cost-grid" aria-label="Consumo local">
        <article class="ft-customer-panel ft-customer-cost-card">
            <div class="ft-customer-panel-heading">
                <div><span>CONSUMO</span><h2>Custo estimado de IA</h2><p>Estimativa local em USD para {{ mb_strtolower($period['label']) }}</p></div>
                <span class="ft-customer-panel-symbol"><i class="bi bi-cpu" aria-hidden="true"></i></span>
            </div>
            @if($aiUsage['calls'] > 0)
                <strong class="ft-customer-cost-total">USD {{ number_format($aiUsage['estimated_cost_usd'], 6, ',', '.') }}</strong>
                <div class="ft-customer-ai-totals"><span>{{ number_format($aiUsage['calls'], 0, ',', '.') }} chamadas</span><span>{{ number_format($aiUsage['input_tokens'], 0, ',', '.') }} tokens de entrada</span><span>{{ number_format($aiUsage['output_tokens'], 0, ',', '.') }} tokens de saída</span><span>{{ number_format($aiUsage['total_tokens'], 0, ',', '.') }} tokens totais</span></div>
                <div class="ft-customer-breakdown">
                    @foreach($aiUsage['by_feature'] as $item)
                        <div><span>{{ $item['label'] }} <small>({{ $item['calls'] }})</small></span><strong>USD {{ number_format($item['estimated_cost_usd'], 6, ',', '.') }}</strong></div>
                    @endforeach
                </div>
                @if($aiUsage['has_unpriced_usage'])<p class="ft-customer-notice"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> O total pode ser parcial: há consumo com custo local desconhecido ou zerado.</p>@endif
            @else
                <div class="ft-customer-empty is-compact">Nenhum consumo de IA no período.</div>
            @endif
        </article>

        @if($hasMetaEntitlement)
            <article class="ft-customer-panel ft-customer-meta-card" data-meta-component="classification">
                <div class="ft-customer-panel-heading"><div><span>META</span><h2>Classificação das mensagens</h2><p>Disponível após integração com a fonte oficial.</p></div><i class="bi bi-meta" aria-hidden="true"></i></div>
                <div class="ft-customer-empty is-compact">Dados da Meta ainda não disponíveis</div>
            </article>
            <article class="ft-customer-panel ft-customer-meta-card" data-meta-component="cost-detail">
                <div class="ft-customer-panel-heading"><div><span>CONSUMO META</span><h2>Custos Meta</h2><p>Nenhum valor é inferido a partir das mensagens locais.</p></div><i class="bi bi-wallet2" aria-hidden="true"></i></div>
                <div class="ft-customer-empty is-compact">Dados da Meta ainda não disponíveis</div>
            </article>
        @endif
    </section>

</div>
@endsection
