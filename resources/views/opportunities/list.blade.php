@extends('layouts.painel')
@section('title', 'Oportunidades')
@section('content')
<div class="container-erpro">
    <h1>Oportunidades</h1>
    <a href="{{ route('opportunities.index') }}">Ver quadro por etapas</a>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Oportunidade</th><th>Contato</th><th>Responsável</th><th>Etapa</th><th>Valor estimado</th></tr></thead>
            <tbody>
                @foreach($opportunities as $opportunity)
                <tr>
                    <td><a href="{{ route('opportunities.show', $opportunity) }}">{{ $opportunity->title }}</a></td>
                    <td>{{ $opportunity->contact?->name ?? 'Sem contato' }}</td>
                    <td>{{ $opportunity->owner?->name ?? 'Sem responsável' }}</td>
                    <td>{{ $opportunity->stage?->name }}</td>
                    <td>R$ {{ number_format($opportunity->estimated_value / 100, 2, ',', '.') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $opportunities->links() }}
</div>
@endsection
