@extends('layouts.painel')
@section('title', 'Venda manual de mesas')
@section('content')
<div class="page-header"><div><h1>Venda manual de mesas</h1><p>Registre pagamentos recebidos fora dos gateways integrados.</p></div></div>
<div class="erpro-card" style="padding:0;overflow:hidden;"><div class="table-responsive"><table class="table mb-0">
    <thead><tr><th>Evento</th><th>Data</th><th>Vendas</th><th></th></tr></thead><tbody>
    @forelse($events as $event)
        <tr><td><strong>{{ $event->name }}</strong></td><td>{{ $event->starts_at->format('d/m/Y H:i') }}</td><td>{{ $event->salesAreOpen() ? 'Abertas' : 'Fora do período' }}</td><td><a class="btn-outline-erpro" href="{{ route('events.sales.show', $event) }}">Abrir vendas</a></td></tr>
    @empty
        <tr><td colspan="4" style="padding:24px;color:#64748b;">Nenhum evento disponível para seu perfil.</td></tr>
    @endforelse
    </tbody>
</table></div></div>
@endsection
