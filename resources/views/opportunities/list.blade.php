@extends('layouts.painel')
@section('title', 'Oportunidades')
@section('content')
<div class="container-erpro">
    <div class="page-header-erpro ft-page-heading"><div><h1>Oportunidades</h1><p>Consulte negociações, responsáveis, etapa e valor estimado.</p></div><a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.index') }}">Ver quadro por etapas</a></div>
    @if($opportunities->isEmpty())
        <div class="ft-empty-state"><strong>Nenhuma oportunidade encontrada</strong><p>Crie uma oportunidade em uma conversa para acompanhá-la aqui.</p></div>
    @else
        <div class="erpro-card table-responsive-erpro ft-desktop-records"><table class="table-erpro"><thead><tr><th>Oportunidade</th><th>Contato</th><th>Responsável</th><th>Etapa</th><th>Valor estimado</th></tr></thead><tbody>
            @foreach($opportunities as $opportunity)<tr><td><a href="{{ route('opportunities.show', $opportunity) }}">{{ $opportunity->title }}</a></td><td>{{ $opportunity->contact?->name ?? 'Sem contato' }}</td><td>{{ $opportunity->owner?->name ?? 'Sem responsável' }}</td><td>{{ $opportunity->stage?->name ?? 'Sem etapa' }}</td><td>R$ {{ number_format($opportunity->estimated_value / 100, 2, ',', '.') }}</td></tr>@endforeach
        </tbody></table></div>
        <div class="ft-mobile-records" aria-label="Lista de oportunidades">
            @foreach($opportunities as $opportunity)
                <article class="ft-mobile-record-card"><header><strong><a href="{{ route('opportunities.show', $opportunity) }}">{{ $opportunity->title }}</a></strong><span class="ft-mobile-record-status">{{ $opportunity->stage?->name ?? 'Sem etapa' }}</span></header><p>{{ $opportunity->contact?->name ?? 'Sem contato' }}</p><details><summary>Ver detalhes</summary><div class="ft-mobile-record-details"><p><strong>Responsável:</strong> {{ $opportunity->owner?->name ?? 'Sem responsável' }}</p><p><strong>Valor estimado:</strong> R$ {{ number_format($opportunity->estimated_value / 100, 2, ',', '.') }}</p><a href="{{ route('opportunities.show', $opportunity) }}">Abrir oportunidade</a></div></details></article>
            @endforeach
        </div>
        {{ $opportunities->links() }}
    @endif
</div>
@endsection
