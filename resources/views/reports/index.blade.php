@extends('layouts.painel')
@section('title', 'Visão geral')

@php
    $slaStatusLabels = [
        'not_configured' => 'Sem SLA',
        'pending' => 'No prazo',
        'at_risk' => 'Em risco',
        'overdue' => 'Atrasado',
        'on_time' => 'Respondido no prazo',
        'late' => 'Respondido fora do prazo',
    ];

    $slaBadgeMap = [
        'not_configured' => 'badge-gray',
        'pending' => 'badge-green',
        'at_risk' => 'badge-yellow',
        'overdue' => 'badge-red',
        'on_time' => 'badge-green',
        'late' => 'badge-red',
    ];

    $originLabels = [
        'whatsapp' => 'WhatsApp',
        'internal_portal' => 'Portal interno',
    ];

    $formatMinutes = function (?int $minutes): string {
        if ($minutes === null) {
            return '-';
        }

        if ($minutes < 60) {
            return $minutes . ' min';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest > 0 ? "{$hours}h {$rest}min" : "{$hours}h";
    };

    $formatUsd = function (float $value): string {
        return 'US$ ' . number_format($value, 4, ',', '.');
    };

    $formatNumber = function (int $value): string {
        return number_format($value, 0, ',', '.');
    };

    $formatMoney = function (?int $amount): string {
        return \App\Support\BrazilianMoney::format($amount);
    };

    $conversationTitle = function ($conversation): string {
        if ($conversation->isInternalPortal()) {
            return trim(($conversation->internalReferenceCode() ?: 'Interno') . ' - ' . ($conversation->subject ?: 'Solicitacao interna'));
        }

        return $conversation->contact?->name ?: ($conversation->contact?->phone ?: 'Contato sem nome');
    };
@endphp

@section('content')
<div class="page-header reports-page-header">
    <span class="visually-hidden">Relatorios e SLA</span>
    <div>
        <h1>Visão geral</h1>
        <p>
            Indicadores operacionais e comerciais para acompanhar a qualidade do atendimento,
            @if($reportScope === 'department_manager')
                limitada aos departamentos sob sua gestao.
            @else
                com foco em risco, produtividade, pagamentos e consumo tecnico da plataforma.
            @endif
        </p>
    </div>
    <div class="reports-header-actions">
        <a href="{{ route('help.reports-roadmap') }}" class="btn-outline-erpro">
            <i class="bi bi-journal-text"></i> Roadmap
        </a>
        <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-left"></i> Central
        </a>
    </div>
</div>

<details class="reports-filter-disclosure">
    <summary><span><i class="bi bi-sliders"></i> Período e filtros</span><small>{{ \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') }} a {{ \Carbon\Carbon::parse($dateTo)->format('d/m/Y') }}</small></summary>
<div id="reportsFilterCard" class="erpro-card reports-filter-card">
    <form method="GET" action="{{ route('reports.index') }}" class="row g-3 align-items-end">
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">De</label>
            <input type="date" name="date_from" value="{{ $dateFrom }}" class="form-control-erpro">
        </div>
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">Ate</label>
            <input type="date" name="date_to" value="{{ $dateTo }}" class="form-control-erpro">
        </div>
        <div class="col-lg-3">
            <label class="form-label-erpro">Departamentos</label>
            <select name="department_ids[]" class="form-control-erpro" multiple size="4">
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected($departmentIds->contains($department->id))>{{ $department->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-lg-2">
            <label class="form-label-erpro">Atendentes</label>
            <select name="attendant_ids[]" class="form-control-erpro" multiple size="4">
                @foreach($attendants as $attendant)
                    <option value="{{ $attendant->id }}" @selected($attendantIds->contains($attendant->id))>{{ $attendant->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-sm-6 col-lg-1">
            <label class="form-label-erpro">Situacao</label>
            <select name="status" class="form-control-erpro">
                <option value="open" @selected($status === 'open')>Abertos</option>
                <option value="closed" @selected($status === 'closed')>Encerrados</option>
                <option value="all" @selected($status === 'all')>Todos</option>
            </select>
        </div>
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">Tipo</label>
            <select name="conversation_type" class="form-control-erpro">
                <option value="all" @selected($conversationType === 'all')>Todos</option>
                <option value="external" @selected($conversationType === 'external')>WhatsApp</option>
                <option value="internal" @selected($conversationType === 'internal')>Interno</option>
                <option value="ticket" @selected($conversationType === 'ticket')>Chamado</option>
            </select>
        </div>
        <div class="col-lg-1">
            <button type="submit" class="btn-primary-erpro w-100 justify-content-center">
                <i class="bi bi-search"></i>
            </button>
        </div>
        <div class="col-12"><hr class="my-1"></div>
        <div class="col-md-3">
            <label class="form-label-erpro">Buscar no financeiro</label>
            <input type="text" name="payment_search" value="{{ $paymentSearch }}" class="form-control-erpro" placeholder="Cliente, produto, referencia, CPF, telefone...">
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Data financeira</label>
            <select name="payment_date_field" class="form-control-erpro">
                <option value="created_at" @selected($paymentDateField === 'created_at')>Criacao da cobranca</option>
                <option value="paid_at" @selected($paymentDateField === 'paid_at')>Pagamento</option>
                <option value="expires_at" @selected($paymentDateField === 'expires_at')>Expiracao</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Status do pagamento</label>
            <select name="payment_statuses[]" class="form-control-erpro" multiple size="4">
                @foreach($paymentStatusOptions as $paymentStatusKey => $paymentStatusLabel)
                    <option value="{{ $paymentStatusKey }}" @selected($paymentStatuses->contains($paymentStatusKey))>{{ $paymentStatusLabel }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Provider</label>
            <select name="payment_providers[]" class="form-control-erpro" multiple size="4">
                @foreach($paymentProviderOptions as $paymentProviderKey => $paymentProviderLabel)
                    <option value="{{ $paymentProviderKey }}" @selected($paymentProviders->contains($paymentProviderKey))>{{ $paymentProviderLabel }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label-erpro">Produtos</label>
            <select name="product_ids[]" class="form-control-erpro" multiple size="4">
                @foreach($products as $product)
                    <option value="{{ $product->id }}" @selected($productIds->contains($product->id))>{{ $product->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Cobrado por</label>
            <select name="payment_created_by_ids[]" class="form-control-erpro" multiple size="4">
                @foreach($attendants as $attendant)
                    <option value="{{ $attendant->id }}" @selected($paymentCreatedByIds->contains($attendant->id))>{{ $attendant->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Valor minimo</label>
            <input type="text" name="payment_amount_min" value="{{ $paymentAmountMin }}" class="form-control-erpro js-money-input" inputmode="decimal" placeholder="0,00">
        </div>
        <div class="col-md-2">
            <label class="form-label-erpro">Valor maximo</label>
            <input type="text" name="payment_amount_max" value="{{ $paymentAmountMax }}" class="form-control-erpro js-money-input" inputmode="decimal" placeholder="0,00">
        </div>
        <div class="col-md-6 d-flex justify-content-end gap-2">
            <a href="{{ route('reports.index') }}" class="btn-outline-erpro">
                <i class="bi bi-arrow-counterclockwise"></i> Limpar
            </a>
            <a href="{{ route('reports.export-payments-xls', request()->query()) }}" class="btn-outline-erpro">
                <i class="bi bi-file-earmark-excel"></i> Exportar XLS
            </a>
        </div>
    </form>
</div>
</details>

<div id="reportsKpiGrid" class="reports-kpi-grid">
    <div class="reports-kpi reports-kpi-primary">
        <div class="reports-kpi-label">Saude do SLA</div>
        <div class="reports-kpi-value">{{ $summary['sla_health_percent'] !== null ? $summary['sla_health_percent'] . '%' : '-' }}</div>
        <div class="reports-kpi-note">Atendimentos dentro do prazo do departamento.</div>
    </div>
    <div class="reports-kpi reports-kpi-danger">
        <div class="reports-kpi-label">Atrasados agora</div>
        <div class="reports-kpi-value">{{ $summary['overdue_total'] }}</div>
        <div class="reports-kpi-note">{{ $summary['department_overdue'] }} depto / {{ $summary['attendant_overdue'] }} atendente.</div>
    </div>
    <div class="reports-kpi reports-kpi-warning">
        <div class="reports-kpi-label">Em risco</div>
        <div class="reports-kpi-value">{{ $summary['at_risk_total'] }}</div>
        <div class="reports-kpi-note">Ja chegaram ao tempo de aviso.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Sem responsavel</div>
        <div class="reports-kpi-value">{{ $summary['unassigned'] }}</div>
        <div class="reports-kpi-note">Media sem dono: {{ $formatMinutes($summary['avg_unassigned_minutes']) }}.</div>
    </div>
</div>

<details class="reports-more-metrics">
    <summary>Ver mais indicadores <i class="bi bi-chevron-down"></i></summary>
    <div class="reports-kpi-grid reports-kpi-grid-secondary">
    <div class="reports-kpi">
        <div class="reports-kpi-label">Atendimentos</div>
        <div class="reports-kpi-value">{{ $summary['total'] }}</div>
        <div class="reports-kpi-note">{{ $summary['open'] }} abertos / {{ $summary['waiting'] }} aguardando / {{ $summary['closed'] }} encerrados.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Media 1a resp. depto</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_department_first_response_minutes']) }}</div>
        <div class="reports-kpi-note">Calculado apenas onde houve resposta.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Media 1a resp. atendente</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_attendant_first_response_minutes']) }}</div>
        <div class="reports-kpi-note">Primeira resposta apos atribuicao.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Fora do horario</div>
        <div class="reports-kpi-value">{{ $summary['outside_hours_percent'] }}%</div>
        <div class="reports-kpi-note">{{ $summary['outside_hours'] }} atendimento(s) no recorte.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Tempo medio de resolucao</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_resolution_minutes']) }}</div>
        <div class="reports-kpi-note">Media dos atendimentos encerrados.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Mensagens totais</div>
        <div class="reports-kpi-value">{{ $summary['messages_total'] }}</div>
        <div class="reports-kpi-note">Todas as mensagens do recorte.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Mensagens de atendentes</div>
        <div class="reports-kpi-value">{{ $summary['messages_attendants'] }}</div>
        <div class="reports-kpi-note">Respostas manuais da equipe.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Mensagens de clientes</div>
        <div class="reports-kpi-value">{{ $summary['messages_customers'] }}</div>
        <div class="reports-kpi-note">Cliente ou solicitante interno.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Mensagens automaticas</div>
        <div class="reports-kpi-value">{{ $summary['messages_automatic'] }}</div>
        <div class="reports-kpi-note">Mensagens do sistema e automacoes.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Transferencias</div>
        <div class="reports-kpi-value">{{ $summary['department_transfers'] + $summary['user_transfers'] }}</div>
        <div class="reports-kpi-note">{{ $summary['department_transfers'] }} depto / {{ $summary['user_transfers'] }} atendente.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Chamadas de API</div>
        <div class="reports-kpi-value">{{ $formatNumber($summary['api_calls'] ?? 0) }}</div>
        <div class="reports-kpi-note">{{ $formatNumber($summary['api_total_tokens'] ?? 0) }} tokens no recorte.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Custo estimado API</div>
        <div class="reports-kpi-value">{{ $formatUsd((float) ($summary['api_cost_usd'] ?? 0)) }}</div>
        <div class="reports-kpi-note">{{ $formatNumber($summary['api_input_tokens'] ?? 0) }} entrada / {{ $formatNumber($summary['api_output_tokens'] ?? 0) }} saida.</div>
    </div>
</div>
</details>

<div class="reports-split-grid">
    <div class="erpro-card reports-action-card">
        <div class="reports-section-heading">
            <div>
                <h2>Fila critica</h2>
                <p>Prioridade de atuacao no recorte atual.</p>
            </div>
            <span class="reports-pill">{{ $summary['critical'] }} itens</span>
        </div>

        @if($criticalRows->isEmpty())
            <div class="reports-empty-state">
                <i class="bi bi-check2-circle"></i>
                <strong>Nenhum atendimento critico encontrado.</strong>
                <span>Os SLAs do recorte estao sob controle.</span>
            </div>
        @else
            <div id="reportsCriticalList" class="reports-critical-list">
                @foreach($criticalRows as $row)
                    @php
                        $conversation = $row['conversation'];
                        $departmentSla = $row['sla']['department'];
                        $attendantSla = $row['sla']['attendant'];
                    @endphp
                    <a href="{{ route('conversations.show', $conversation) }}" class="reports-critical-item">
                        <div class="reports-critical-main">
                            <strong>{{ $conversationTitle($conversation) }}</strong>
                            <span>{{ $conversation->currentDepartment?->name ?? 'Departamento nao definido' }}</span>
                        </div>
                        <div class="reports-critical-badges">
                            @if(in_array($departmentSla['status'], ['overdue', 'late', 'at_risk'], true))
                                <span class="badge-erpro {{ $slaBadgeMap[$departmentSla['status']] }}">Depto: {{ $slaStatusLabels[$departmentSla['status']] }}</span>
                            @endif
                            @if(in_array($attendantSla['status'], ['overdue', 'late', 'at_risk'], true))
                                <span class="badge-erpro {{ $slaBadgeMap[$attendantSla['status']] }}">Atendente: {{ $slaStatusLabels[$attendantSla['status']] }}</span>
                            @endif
                            @if($row['flags']['unassigned'])
                                <span class="badge-erpro badge-gray">Sem responsavel</span>
                            @endif
                            @if($row['flags']['outside_hours'])
                                <span class="badge-erpro badge-yellow">Fora do horario</span>
                            @endif
                        </div>
                        <div class="reports-critical-meta">
                            <span>{{ $conversation->last_message_at?->format('d/m H:i') ?? $conversation->created_at?->format('d/m H:i') }}</span>
                            <i class="bi bi-arrow-right"></i>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    <div class="reports-side-stack">
        <div class="erpro-card reports-mix-card">
            <div class="reports-section-heading">
                <div>
                    <h2>Canais</h2>
                    <p>Origem dos atendimentos analisados.</p>
                </div>
            </div>
            <div class="reports-channel-grid">
                <div>
                    <span>WhatsApp / externo</span>
                    <strong>{{ $summary['external'] }}</strong>
                </div>
                <div>
                    <span>Portal interno</span>
                    <strong>{{ $summary['internal'] }}</strong>
                </div>
                <div>
                    <span>Tickets</span>
                    <strong>{{ $summary['tickets'] }}</strong>
                </div>
                <div>
                    <span>Reabertos</span>
                    <strong>{{ $summary['reopened'] }}</strong>
                </div>
            </div>
        </div>

        <div class="erpro-card reports-volume-card">
            <div class="reports-section-heading">
                <div>
                    <h2>Volume diario</h2>
                    <p>Entradas por dia no periodo.</p>
                </div>
            </div>

            @if($volumeByDate->isEmpty())
                <div class="reports-muted">Nenhum atendimento encontrado no periodo selecionado.</div>
            @else
                <div class="reports-volume-list">
                    @foreach($volumeByDate as $point)
                        <div class="reports-volume-row">
                            <span>{{ $point['label'] }}</span>
                            <div><i style="width:{{ max(4, (int) round(($point['total'] / $maxVolume) * 100)) }}%;"></i></div>
                            <strong>{{ $point['total'] }}</strong>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="erpro-card reports-volume-card">
            <div class="reports-section-heading">
                <div>
                    <h2>Consumo de API</h2>
                    <p>Historico por data de uso de IA, tokens e custo estimado.</p>
                </div>
            </div>

            @if($apiUsageByDate->isEmpty())
                <div class="reports-muted">Sem consumo de API registrado no periodo.</div>
            @else
                @php
                    $maxApiTokens = max(1, (int) $apiUsageByDate->max('total_tokens'));
                @endphp
                <div class="reports-volume-list">
                    @foreach($apiUsageByDate as $point)
                        <div class="reports-volume-row" style="grid-template-columns:64px 1fr 72px 100px;">
                            <span>{{ $point['label'] }}</span>
                            <div><i style="width:{{ max(4, (int) round((($point['total_tokens'] ?: 0) / $maxApiTokens) * 100)) }}%;"></i></div>
                            <strong>{{ $formatNumber($point['calls']) }}</strong>
                            <strong>{{ $formatUsd((float) $point['estimated_cost_usd']) }}</strong>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Historico de consumo de API</h2>
            <p>Registro das chamadas de IA por recurso, modelo, tokens e custo estimado.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Data</th>
                <th>Recurso</th>
                <th>Modelo</th>
                <th>Atendimento</th>
                <th>Entrada</th>
                <th>Saida</th>
                <th>Total</th>
                <th>Custo</th>
            </tr>
        </thead>
        <tbody>
            @forelse($apiUsageLogs as $log)
                <tr>
                    <td>{{ $log->created_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>
                        <strong>{{ strtoupper($log->provider) }}</strong>
                        <div class="reports-cell-sub">{{ $log->feature }}</div>
                    </td>
                    <td>{{ $log->model ?: '-' }}</td>
                    <td>
                        @if($log->conversation)
                            <strong>{{ $conversationTitle($log->conversation) }}</strong>
                        @else
                            -
                        @endif
                    </td>
                    <td>{{ $formatNumber((int) $log->input_tokens) }}</td>
                    <td>{{ $formatNumber((int) $log->output_tokens) }}</td>
                    <td>{{ $formatNumber((int) $log->total_tokens) }}</td>
                    <td>{{ $formatUsd((float) $log->estimated_cost_usd) }}</td>
                </tr>
            @empty
                <tr>
                    <td style="text-align:center;color:#9ca3af;">Nenhum consumo</td>
                    <td style="color:#9ca3af;">-</td>
                    <td style="color:#9ca3af;">-</td>
                    <td style="color:#9ca3af;">Periodo selecionado</td>
                    <td style="color:#9ca3af;">0</td>
                    <td style="color:#9ca3af;">0</td>
                    <td style="color:#9ca3af;">0</td>
                    <td style="color:#9ca3af;">US$ 0,0000</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Produtividade por atendente</h2>
            <p>Visao de carga, respostas enviadas, encerramentos e tempo medio de resolucao.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Atendente</th>
                <th>Atribuidos</th>
                <th>Em aberto</th>
                <th>Encerrados</th>
                <th>Respostas enviadas</th>
                <th>Media 1a resposta</th>
                <th>Media de resolucao</th>
            </tr>
        </thead>
        <tbody>
            @foreach($productivityByAttendant as $row)
                <tr>
                    <td><strong>{{ $row['attendant'] }}</strong></td>
                    <td>{{ $row['assigned_total'] }}</td>
                    <td>{{ $row['open_total'] }}</td>
                    <td>{{ $row['closed_total'] }}</td>
                    <td>{{ $row['outbound_messages'] }}</td>
                    <td>{{ $formatMinutes($row['avg_first_response_minutes']) }}</td>
                    <td>{{ $formatMinutes($row['avg_resolution_minutes']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="reports-split-grid">
    <div class="erpro-card reports-table-card table-responsive-erpro">
        <div class="reports-section-heading">
            <div>
                <h2>Transferencias entre departamentos</h2>
                <p>Principais rotas de encaminhamento no periodo.</p>
            </div>
        </div>
        <table class="table-erpro js-erpro-datatable" data-datatable-mode="compact" data-page-length="6">
            <thead>
                <tr>
                    <th>Origem</th>
                    <th>Destino</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($departmentTransfers as $row)
                    <tr>
                        <td>{{ $row['from'] }}</td>
                        <td><strong>{{ $row['to'] }}</strong></td>
                        <td>{{ $row['total'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="erpro-card reports-table-card table-responsive-erpro">
        <div class="reports-section-heading">
            <div>
                <h2>Transferencias entre atendentes</h2>
                <p>Redistribuicao individual de atendimentos.</p>
            </div>
        </div>
        <table class="table-erpro js-erpro-datatable" data-datatable-mode="compact" data-page-length="6">
            <thead>
                <tr>
                    <th>Origem</th>
                    <th>Destino</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($userTransfers as $row)
                    <tr>
                        <td>{{ $row['from'] }}</td>
                        <td><strong>{{ $row['to'] }}</strong></td>
                        <td>{{ $row['total'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Resumo por departamento</h2>
            <p>Departamentos com maior volume e pendencias de SLA.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Departamento</th>
                <th>Total</th>
                <th>Saude SLA</th>
                <th>Media 1a resposta</th>
                <th>Depto atrasado</th>
                <th>Depto em risco</th>
                <th>Atendente atrasado</th>
                <th>Sem responsavel</th>
            </tr>
        </thead>
        <tbody>
            @foreach($departmentSummary as $row)
                <tr>
                    <td><strong>{{ $row['department'] }}</strong></td>
                    <td>{{ $row['total'] }}</td>
                    <td>
                        {{ $row['healthy_percent'] !== null ? $row['healthy_percent'] . '%' : '-' }}
                        @if($row['healthy_percent'] !== null)
                            <div class="reports-mini-bar"><i style="width:{{ $row['healthy_percent'] }}%;"></i></div>
                        @endif
                    </td>
                    <td>{{ $formatMinutes($row['avg_first_response_minutes']) }}</td>
                    <td>{{ $row['overdue_department'] }}</td>
                    <td>{{ $row['at_risk_department'] }}</td>
                    <td>{{ $row['overdue_attendant'] }}</td>
                    <td>{{ $row['unassigned'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>SLA por atendente</h2>
            <p>Ranking de carga individual, atrasos e tempo medio de primeira resposta.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Atendente</th>
                <th>Departamento atual</th>
                <th>Total atribuido</th>
                <th>Saude SLA</th>
                <th>Media 1a resposta</th>
                <th>Em risco</th>
                <th>Atrasados</th>
            </tr>
        </thead>
        <tbody>
            @foreach($attendantSummary as $row)
                <tr>
                    <td><strong>{{ $row['attendant'] }}</strong></td>
                    <td>{{ $row['department'] }}</td>
                    <td>{{ $row['total'] }}</td>
                    <td>
                        {{ $row['healthy_percent'] !== null ? $row['healthy_percent'] . '%' : '-' }}
                        @if($row['healthy_percent'] !== null)
                            <div class="reports-mini-bar"><i style="width:{{ $row['healthy_percent'] }}%;"></i></div>
                        @endif
                    </td>
                    <td>{{ $formatMinutes($row['avg_first_response_minutes']) }}</td>
                    <td>{{ $row['at_risk'] }}</td>
                    <td>{{ $row['overdue'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Atendimentos do recorte</h2>
            <p>Listagem completa com prazos, responsavel e sinais de atencao.</p>
        </div>
    </div>

    <table class="table-erpro reports-detail-table js-erpro-datatable" data-datatable-mode="full" data-page-length="15">
        <thead>
            <tr>
                <th>Atendimento</th>
                <th>Departamento</th>
                <th>Responsavel</th>
                <th>SLA departamento</th>
                <th>SLA atendente</th>
                <th>Sinais</th>
                <th>Status</th>
                <th class="no-sort">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
                @php
                    $conversation = $row['conversation'];
                    $departmentSla = $row['sla']['department'];
                    $attendantSla = $row['sla']['attendant'];
                @endphp
                <tr>
                    <td>
                        <strong>{{ $conversationTitle($conversation) }}</strong>
                        <div class="reports-cell-sub">
                            {{ $originLabels[$conversation->origin] ?? $conversation->origin }}
                            @if($conversation->contact?->phone)
                                - {{ $conversation->contact->phone }}
                            @endif
                        </div>
                    </td>
                    <td>{{ $conversation->currentDepartment?->name ?? '-' }}</td>
                    <td>{{ $conversation->assignedUser?->name ?? 'Fila do departamento' }}</td>
                    <td>
                        <span class="badge-erpro {{ $slaBadgeMap[$departmentSla['status']] ?? 'badge-gray' }}">
                            {{ $slaStatusLabels[$departmentSla['status']] ?? $departmentSla['status'] }}
                        </span>
                        <div class="reports-cell-sub">
                            @if($departmentSla['deadline_at'])
                                Prazo {{ $departmentSla['deadline_at']->format('d/m H:i') }}
                            @elseif($departmentSla['status'] === 'not_configured')
                                Configure no departamento
                            @endif
                            @if($departmentSla['remaining_minutes'] !== null && in_array($departmentSla['status'], ['pending', 'at_risk'], true))
                                - restam {{ $formatMinutes((int) $departmentSla['remaining_minutes']) }}
                            @endif
                        </div>
                    </td>
                    <td>
                        <span class="badge-erpro {{ $slaBadgeMap[$attendantSla['status']] ?? 'badge-gray' }}">
                            {{ $slaStatusLabels[$attendantSla['status']] ?? $attendantSla['status'] }}
                        </span>
                        <div class="reports-cell-sub">
                            @if($attendantSla['deadline_at'])
                                Prazo {{ $attendantSla['deadline_at']->format('d/m H:i') }}
                            @elseif($attendantSla['status'] === 'not_configured')
                                Atribua atendente
                            @endif
                            @if($attendantSla['remaining_minutes'] !== null && in_array($attendantSla['status'], ['pending', 'at_risk'], true))
                                - restam {{ $formatMinutes((int) $attendantSla['remaining_minutes']) }}
                            @endif
                        </div>
                    </td>
                    <td>
                        <div class="reports-flags">
                            @if($row['flags']['ticket'])
                                <span>Ticket</span>
                            @endif
                            @if($row['flags']['unassigned'])
                                <span>Sem responsavel</span>
                            @endif
                            @if($row['flags']['outside_hours'])
                                <span>Fora do horario</span>
                            @endif
                            @if($row['severity_score'] === 0)
                                <span class="is-soft">Normal</span>
                            @endif
                        </div>
                    </td>
                    <td>{{ \App\Models\Conversation::statusLabel($conversation->status) }}</td>
                    <td>
                        <a href="{{ route('conversations.show', $conversation) }}" class="btn-outline-erpro reports-open-button">
                            <i class="bi bi-eye"></i> Abrir
                        </a>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@include('reports.partials.payments')
@endsection
