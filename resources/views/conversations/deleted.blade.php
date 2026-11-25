@extends('layouts.painel')
@section('title', 'Atendimentos excluídos')

@section('content')
<div class="erpro-card" style="padding:24px;">
    <h1>Atendimentos excluídos</h1>
    <p>O histórico e os anexos são preservados. Restaure um atendimento para exibi-lo novamente na central.</p>
    <a href="{{ route('conversations.index') }}">Voltar à central</a>
    <div class="table-responsive-erpro" style="margin-top:20px;">
        <table class="table erpro-table">
            <thead><tr><th>Contato</th><th>Departamento</th><th>Excluído em</th><th>Excluído por</th><th>Ação</th></tr></thead>
            <tbody>
            @forelse($conversations as $conversation)
                <tr>
                    <td>{{ $conversation->contact?->name ?: ($conversation->subject ?: '#'.$conversation->id) }}</td>
                    <td>{{ $conversation->currentDepartment?->name ?? '—' }}</td>
                    <td>{{ $conversation->deleted_at?->format('d/m/Y H:i') }}</td>
                    <td>{{ $conversation->deletedBy?->name ?? '—' }}</td>
                    <td>
                        <form method="POST" action="{{ route('conversations.restore', $conversation->id) }}">
                            @csrf
                            <button type="submit" class="btn-primary-erpro">Restaurar</button>
                        </form>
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
