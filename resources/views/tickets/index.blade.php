@extends('layouts.painel')
@section('title', 'Chamados')

@php
    $statusStyles = [
        'waiting' => 'badge-blue',
        'analysis' => 'badge-yellow',
        'open' => 'badge-green',
        'paused' => 'badge-gray',
        'resolved' => 'badge-green',
        'canceled' => 'badge-red',
        'closed' => 'badge-gray',
    ];
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1>Central de chamados</h1>
        <p>Visao operacional dos tickets internos, com status, cliente, responsavel e historico de atendimento.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="{{ route('inventory.index') }}" class="btn-outline-erpro">
            <i class="bi bi-box-seam"></i> Inventario
        </a>
        <a href="{{ route('internal-requests.create') }}" class="btn-primary-erpro">
            <i class="bi bi-ticket-detailed"></i> Novo chamado
        </a>
    </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:14px;margin-bottom:18px;">
    <div class="erpro-card"><div style="font-size:12px;color:#64748b;">Total</div><strong style="font-size:28px;">{{ $summary['total'] }}</strong></div>
    <div class="erpro-card"><div style="font-size:12px;color:#64748b;">Abertos</div><strong style="font-size:28px;color:#1d4ed8;">{{ $summary['open'] }}</strong></div>
    <div class="erpro-card"><div style="font-size:12px;color:#64748b;">Finalizados</div><strong style="font-size:28px;color:#059669;">{{ $summary['resolved'] }}</strong></div>
    <div class="erpro-card"><div style="font-size:12px;color:#64748b;">Cancelados</div><strong style="font-size:28px;color:#dc2626;">{{ $summary['canceled'] }}</strong></div>
    <div class="erpro-card"><div style="font-size:12px;color:#64748b;">Alta prioridade</div><strong style="font-size:28px;color:#b91c1c;">{{ $summary['high_priority'] }}</strong></div>
</div>

<div class="erpro-card" style="margin-bottom:18px;">
    <form method="GET" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:12px;align-items:end;">
        <div>
            <label class="form-label-erpro">Status</label>
            <select name="status" class="form-control-erpro">
                <option value="">Todos</option>
                @foreach($statusOptions as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label-erpro">Departamento</label>
            <select name="department_id" class="form-control-erpro">
                <option value="">Todos</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((string) request('department_id') === (string) $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
        </div>
        <div style="display:flex;gap:10px;">
            <button type="submit" class="btn-primary-erpro"><i class="bi bi-funnel"></i> Filtrar</button>
            <a href="{{ route('tickets.index') }}" class="btn-outline-erpro">Limpar</a>
        </div>
    </form>
</div>

<div class="erpro-card table-responsive-erpro ft-desktop-records">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-mobile-mode="compact" data-page-length="10">
        <thead>
            <tr>
                <th>Chamado</th>
                <th>Departamento</th>
                <th>Cliente</th>
                <th>Responsavel</th>
                <th>Status</th>
                <th>Prioridade</th>
                <th>Atualizacao</th>
                <th class="no-sort">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $ticket)
                <tr>
                    <td>
                        <strong>{{ $ticket->internalReferenceCode() }} · {{ $ticket->subject ?: 'Chamado interno' }}</strong>
                        <div style="font-size:12px;color:#6b7280;max-width:340px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            {{ $ticket->metadata['internal_ticket_details'] ?? $ticket->last_message ?? '-' }}
                        </div>
                        <div style="font-size:12px;color:#94a3b8;margin-top:4px;">
                            {{ $ticket->ticketLocationLabel() }}
                            @if($ticket->metadata['internal_ticket_equipment'] ?? null)
                                · {{ $ticket->metadata['internal_ticket_equipment'] }}
                            @endif
                        </div>
                    </td>
                    <td><span class="badge-erpro badge-blue">{{ $ticket->currentDepartment?->name ?? '-' }}</span></td>
                    <td>
                        <strong>{{ $ticket->ticketCustomerName() }}</strong>
                        <div style="font-size:12px;color:#6b7280;">Aberto por {{ $ticket->requesterDisplayName() }}</div>
                    </td>
                    <td>{{ $ticket->assignedUser?->name ?? 'Fila do departamento' }}</td>
                    <td><span class="badge-erpro {{ $statusStyles[$ticket->status] ?? 'badge-gray' }}">{{ \App\Models\Conversation::ticketStatusLabel($ticket->status) }}</span></td>
                    <td><span class="badge-erpro {{ in_array($ticket->priority, ['high', 'urgent'], true) ? 'badge-red' : 'badge-gray' }}">{{ \App\Models\Conversation::priorityLabel($ticket->priority) }}</span></td>
                    <td>{{ $ticket->last_message_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <a href="{{ route('tickets.show', $ticket) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                <i class="bi bi-window-stack"></i> Operar
                            </a>
                            <a href="{{ route('conversations.show', $ticket) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                                <i class="bi bi-chat-dots"></i> Conversa
                            </a>
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" style="text-align:center;color:#9ca3af;">Nenhum chamado encontrado.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="ft-mobile-records" aria-label="Chamados">
    @forelse($tickets as $ticket)
        <article class="ft-mobile-record-card">
            <header><strong>{{ $ticket->internalReferenceCode() }} · {{ $ticket->subject ?: 'Chamado interno' }}</strong><span class="ft-mobile-record-status">{{ \App\Models\Conversation::ticketStatusLabel($ticket->status) }}</span></header>
            <p>{{ $ticket->ticketCustomerName() }} · {{ $ticket->currentDepartment?->name ?? 'Sem departamento' }}</p>
            <details><summary>Ver detalhes e ações</summary><div class="ft-mobile-record-details">
                <p><strong>Solicitante:</strong> {{ $ticket->requesterDisplayName() }}</p>
                <p><strong>Responsável:</strong> {{ $ticket->assignedUser?->name ?? 'Fila do departamento' }}</p>
                <p><strong>Prioridade:</strong> {{ \App\Models\Conversation::priorityLabel($ticket->priority) }}</p>
                <p><strong>Local:</strong> {{ $ticket->ticketLocationLabel() }}</p>
                <p><strong>Atualização:</strong> {{ $ticket->last_message_at?->format('d/m/Y H:i') ?? 'Sem registro' }}</p>
                <div class="ft-mobile-record-actions"><a class="btn-outline-erpro" href="{{ route('tickets.show', $ticket) }}">Operar chamado</a><a class="btn-outline-erpro" href="{{ route('conversations.show', $ticket) }}">Abrir conversa</a></div>
            </div></details>
        </article>
    @empty <div class="ft-empty-state">Nenhum chamado encontrado.</div> @endforelse
</div>
@endsection
