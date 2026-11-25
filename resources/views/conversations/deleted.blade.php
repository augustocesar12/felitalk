@extends('layouts.painel')
@section('title', 'Atendimentos excluídos')

@section('content')
<div class="erpro-card" style="padding:24px;">
    <h1>Atendimentos excluídos</h1>
    <p>O histórico e os anexos são preservados. A restauração é feita por um gestor com acesso global.</p>
    <a href="{{ route('conversations.index') }}">Voltar à central</a>
    <form method="GET" action="{{ route('conversations.deleted') }}" role="search" style="display:flex;gap:8px;margin-top:18px;max-width:560px;">
        <label class="visually-hidden" for="deletedConversationSearch">Buscar contato excluído</label>
        <input id="deletedConversationSearch" type="search" name="search" value="{{ $search }}" class="form-control-erpro" placeholder="Buscar contato por nome ou telefone">
        <button type="submit" class="btn-primary-erpro"><i class="bi bi-search" aria-hidden="true"></i> Buscar</button>
    </form>
    <div class="table-responsive-erpro" style="margin-top:20px;">
        <table class="table erpro-table">
            <thead><tr><th>Contato</th><th>Departamento</th><th>Excluído em</th><th>Excluído por</th><th>Ação</th></tr></thead>
            <tbody>
            @forelse($conversations as $conversation)
                <tr>
                    <td>{{ $conversation->contact?->name ?: ($conversation->subject ?: '#'.$conversation->id) }}<br><small>{{ $conversation->contact?->phone }}</small></td>
                    <td>{{ $conversation->currentDepartment?->name ?? '—' }}</td>
                    <td>{{ $conversation->deleted_at?->format('d/m/Y H:i') }}</td>
                    <td>{{ $conversation->deletedBy?->name ?? '—' }}</td>
                    <td>
                        @if($canRestore)
                            <form method="POST" action="{{ route('conversations.restore', $conversation->id) }}">
                                @csrf
                                <button type="submit" class="btn-primary-erpro">Restaurar</button>
                            </form>
                        @else
                            <span>Solicite a um gestor</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">Nenhum atendimento excluído.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $conversations->links() }}
</div>
@endsection
