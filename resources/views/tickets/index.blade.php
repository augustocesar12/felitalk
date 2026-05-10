@extends('layouts.painel')
@section('title', 'Chamados e Tickets')

@section('content')
<div class="page-header">
    <div>
        <h1>Chamados e tickets</h1>
        <p>Demandas internas visiveis apenas para administradores, gestores e departamentos habilitados para o modulo de chamados.</p>
    </div>
    <a href="{{ route('internal-requests.create') }}" class="btn-primary-erpro">
        <i class="bi bi-ticket-detailed"></i> Novo chamado
    </a>
</div>

<div class="erpro-card table-responsive-erpro">
    <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-mobile-mode="compact" data-page-length="10">
        <thead>
            <tr>
                <th style="min-width:220px;">Chamado</th>
                <th style="min-width:180px;">Departamento</th>
                <th style="min-width:180px;">Solicitante</th>
                <th style="min-width:160px;">Atendente</th>
                <th style="min-width:120px;">Status</th>
                <th style="min-width:120px;">Prioridade</th>
                <th style="min-width:150px;">Atualizacao</th>
                <th class="no-sort" style="width:100px;">Acoes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $ticket)
                <tr>
                    <td>
                        <strong>{{ $ticket->internalReferenceCode() }} Â· {{ $ticket->subject ?: 'Chamado interno' }}</strong>
                        <div style="font-size:12px;color:#6b7280;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:260px;">
                            {{ $ticket->last_message ?: '-' }}
                        </div>
                    </td>
                    <td><span class="badge-erpro badge-blue">{{ $ticket->currentDepartment?->name ?? '-' }}</span></td>
                    <td>{{ $ticket->requesterUser?->name ?? ($ticket->metadata['requester_name'] ?? 'Nao identificado') }}</td>
                    <td>{{ $ticket->assignedUser?->name ?? 'Fila do departamento' }}</td>
                    <td><span class="badge-erpro {{ $ticket->status === 'closed' ? 'badge-gray' : ($ticket->status === 'waiting' ? 'badge-yellow' : 'badge-green') }}">{{ \App\Models\Conversation::statusLabel($ticket->status) }}</span></td>
                    <td><span class="badge-erpro {{ in_array($ticket->priority, ['high', 'urgent'], true) ? 'badge-red' : 'badge-gray' }}">{{ \App\Models\Conversation::priorityLabel($ticket->priority) }}</span></td>
                    <td>{{ $ticket->last_message_at?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>
                        <a href="{{ route('conversations.show', $ticket) }}" class="btn-outline-erpro" style="padding:6px 10px;font-size:12px;">
                            <i class="bi bi-eye"></i> Abrir
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td style="text-align:center;color:#9ca3af;">Nenhum chamado encontrado.</td>
                    <td></td><td></td><td></td><td></td><td></td><td></td><td></td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
