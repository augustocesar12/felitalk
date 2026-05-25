@extends('layouts.painel')
@section('title', 'Relatórios e SLA')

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

    $conversationTitle = function ($conversation): string {
        if ($conversation->isInternalPortal()) {
            return trim(($conversation->internalReferenceCode() ?: 'Interno') . ' - ' . ($conversation->subject ?: 'Solicitação interna'));
        }

        return $conversation->contact?->name ?: ($conversation->contact?->phone ?: 'Contato sem nome');
    };
@endphp

@section('content')
<div class="page-header reports-page-header">
    <div>
        <h1>Relatórios e SLA</h1>
        <p>Visão operacional dos atendimentos, com foco em risco, atraso e primeira resposta.</p>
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

<div class="erpro-card reports-filter-card">
    <form method="GET" action="{{ route('reports.index') }}" class="row g-3 align-items-end">
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">De</label>
            <input type="date" name="date_from" value="{{ $dateFrom }}" class="form-control-erpro">
        </div>
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">Até</label>
            <input type="date" name="date_to" value="{{ $dateTo }}" class="form-control-erpro">
        </div>
        <div class="col-lg-3">
            <label class="form-label-erpro">Departamento</label>
            <select name="department_id" class="form-control-erpro">
                <option value="">Todos</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((int) $departmentId === $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">Situação</label>
            <select name="status" class="form-control-erpro">
                <option value="open" @selected($status === 'open')>Abertos</option>
                <option value="closed" @selected($status === 'closed')>Encerrados</option>
                <option value="all" @selected($status === 'all')>Todos</option>
            </select>
        </div>
        <div class="col-sm-6 col-lg-2">
            <label class="form-label-erpro">Origem</label>
            <select name="origin" class="form-control-erpro">
                <option value="all" @selected($origin === 'all')>Todas</option>
                <option value="external" @selected($origin === 'external')>Externo</option>
                <option value="internal" @selected($origin === 'internal')>Portal interno</option>
                <option value="tickets" @selected($origin === 'tickets')>Tickets</option>
            </select>
        </div>
        <div class="col-lg-1">
            <button type="submit" class="btn-primary-erpro w-100 justify-content-center">
                <i class="bi bi-search"></i>
            </button>
        </div>
    </form>
</div>

<div class="reports-kpi-grid">
    <div class="reports-kpi reports-kpi-primary">
        <div class="reports-kpi-label">Saúde do SLA</div>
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
        <div class="reports-kpi-note">Já chegaram ao tempo de aviso.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Sem responsável</div>
        <div class="reports-kpi-value">{{ $summary['unassigned'] }}</div>
        <div class="reports-kpi-note">Média sem dono: {{ $formatMinutes($summary['avg_unassigned_minutes']) }}.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Volume analisado</div>
        <div class="reports-kpi-value">{{ $summary['total'] }}</div>
        <div class="reports-kpi-note">{{ $summary['open'] }} abertos / {{ $summary['waiting'] }} aguardando / {{ $summary['closed'] }} encerrados.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Média 1ª resp. depto</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_department_first_response_minutes']) }}</div>
        <div class="reports-kpi-note">Calculado apenas onde houve resposta.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Média 1ª resp. atendente</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_attendant_first_response_minutes']) }}</div>
        <div class="reports-kpi-note">Primeira resposta após atribuição.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Fora do horário</div>
        <div class="reports-kpi-value">{{ $summary['outside_hours_percent'] }}%</div>
        <div class="reports-kpi-note">{{ $summary['outside_hours'] }} atendimento(s) no recorte.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Tempo médio de resolução</div>
        <div class="reports-kpi-value">{{ $formatMinutes($summary['avg_resolution_minutes']) }}</div>
        <div class="reports-kpi-note">Média dos atendimentos encerrados.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Respostas enviadas</div>
        <div class="reports-kpi-value">{{ $summary['outbound_messages'] }}</div>
        <div class="reports-kpi-note">Mensagens ativas dos atendentes.</div>
    </div>
    <div class="reports-kpi">
        <div class="reports-kpi-label">Transferências</div>
        <div class="reports-kpi-value">{{ $summary['department_transfers'] + $summary['user_transfers'] }}</div>
        <div class="reports-kpi-note">{{ $summary['department_transfers'] }} depto / {{ $summary['user_transfers'] }} atendente.</div>
    </div>
</div>

<div class="reports-split-grid">
    <div class="erpro-card reports-action-card">
        <div class="reports-section-heading">
            <div>
                <h2>Fila crítica</h2>
                <p>Prioridade de atuação no recorte atual.</p>
            </div>
            <span class="reports-pill">{{ $summary['critical'] }} itens</span>
        </div>

        @if($criticalRows->isEmpty())
            <div class="reports-empty-state">
                <i class="bi bi-check2-circle"></i>
                <strong>Nenhum atendimento crítico encontrado.</strong>
                <span>Os SLAs do recorte estão sob controle.</span>
            </div>
        @else
            <div class="reports-critical-list">
                @foreach($criticalRows as $row)
                    @php
                        $conversation = $row['conversation'];
                        $departmentSla = $row['sla']['department'];
                        $attendantSla = $row['sla']['attendant'];
                    @endphp
                    <a href="{{ route('conversations.show', $conversation) }}" class="reports-critical-item">
                        <div class="reports-critical-main">
                            <strong>{{ $conversationTitle($conversation) }}</strong>
                            <span>{{ $conversation->currentDepartment?->name ?? 'Departamento não definido' }}</span>
                        </div>
                        <div class="reports-critical-badges">
                            @if(in_array($departmentSla['status'], ['overdue', 'late', 'at_risk'], true))
                                <span class="badge-erpro {{ $slaBadgeMap[$departmentSla['status']] }}">Depto: {{ $slaStatusLabels[$departmentSla['status']] }}</span>
                            @endif
                            @if(in_array($attendantSla['status'], ['overdue', 'late', 'at_risk'], true))
                                <span class="badge-erpro {{ $slaBadgeMap[$attendantSla['status']] }}">Atendente: {{ $slaStatusLabels[$attendantSla['status']] }}</span>
                            @endif
                            @if($row['flags']['unassigned'])
                                <span class="badge-erpro badge-gray">Sem responsável</span>
                            @endif
                            @if($row['flags']['outside_hours'])
                                <span class="badge-erpro badge-yellow">Fora do horário</span>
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
                    <h2>Volume diário</h2>
                    <p>Entradas por dia no período.</p>
                </div>
            </div>

            @if($volumeByDate->isEmpty())
                <div class="reports-muted">Nenhum atendimento encontrado no período selecionado.</div>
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
    </div>
</div>

<div class="erpro-card reports-table-card table-responsive-erpro">
    <div class="reports-section-heading">
        <div>
            <h2>Produtividade por atendente</h2>
            <p>Visão de carga, respostas enviadas, encerramentos e tempo médio de resolução.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Atendente</th>
                <th>Atribuídos</th>
                <th>Em aberto</th>
                <th>Encerrados</th>
                <th>Respostas enviadas</th>
                <th>Média 1ª resposta</th>
                <th>Média de resolução</th>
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
                <h2>Transferências entre departamentos</h2>
                <p>Principais rotas de encaminhamento no período.</p>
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
                <h2>Transferências entre atendentes</h2>
                <p>Redistribuição individual de atendimentos.</p>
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
            <p>Departamentos com maior volume e pendências de SLA.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Departamento</th>
                <th>Total</th>
                <th>Saúde SLA</th>
                <th>Média 1ª resposta</th>
                <th>Depto atrasado</th>
                <th>Depto em risco</th>
                <th>Atendente atrasado</th>
                <th>Sem responsável</th>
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
            <p>Ranking de carga individual, atrasos e tempo médio de primeira resposta.</p>
        </div>
    </div>
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="8">
        <thead>
            <tr>
                <th>Atendente</th>
                <th>Departamento atual</th>
                <th>Total atribuído</th>
                <th>Saúde SLA</th>
                <th>Média 1ª resposta</th>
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
            <p>Listagem completa com prazos, responsável e sinais de atenção.</p>
        </div>
    </div>

    <table class="table-erpro reports-detail-table js-erpro-datatable" data-datatable-mode="full" data-page-length="15">
        <thead>
            <tr>
                <th>Atendimento</th>
                <th>Departamento</th>
                <th>Responsável</th>
                <th>SLA departamento</th>
                <th>SLA atendente</th>
                <th>Sinais</th>
                <th>Status</th>
                <th class="no-sort">Ações</th>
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
                                <span>Sem responsável</span>
                            @endif
                            @if($row['flags']['outside_hours'])
                                <span>Fora do horário</span>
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
@endsection
