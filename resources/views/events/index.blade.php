@extends('layouts.painel')
@section('title', 'Eventos e mesas')
@section('content')
<div class="page-header">
    <div><h1>Eventos e mesas</h1><p>Venda guiada pelo WhatsApp, disponibilidade e pagamentos.</p></div>
    <a href="{{ route('events.create') }}" class="btn-primary-erpro"><i class="bi bi-plus-lg"></i> Novo evento</a>
</div>
<div class="erpro-card" style="padding:0;overflow:hidden;">
    <div class="table-responsive"><table class="table mb-0"><thead><tr><th>Evento</th><th>Data</th><th>Vendas</th><th>Status</th><th>Mesas</th><th></th></tr></thead><tbody>
    @forelse($events as $event)
        <tr><td><strong>{{ $event->name }}</strong><br><small class="text-muted">{{ $event->location ?: 'Local não informado' }}</small></td><td>{{ $event->starts_at->format('d/m/Y H:i') }}</td><td>{{ $event->sales_start_at->format('d/m/Y H:i') }}<br>a {{ $event->sales_end_at->format('d/m/Y H:i') }}</td><td>{{ ucfirst($event->status) }}</td><td>{{ $event->tables_count }}</td><td><a class="btn-outline-erpro" href="{{ route('events.show', $event) }}">Abrir painel</a></td></tr>
    @empty<tr><td colspan="6" style="padding:30px;text-align:center;color:#64748b;">Nenhum evento cadastrado.</td></tr>@endforelse
    </tbody></table></div>
</div>
<div style="margin-top:16px;">{{ $events->links() }}</div>
@endsection
