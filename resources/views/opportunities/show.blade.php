@extends('layouts.painel')
@section('title', 'Oportunidade')
@section('content')
<div class="container-erpro">
    <div class="page-header-erpro ft-page-heading"><div><h1>{{ $opportunity->title }}</h1><p>{{ $opportunity->description ?: 'Acompanhe os dados e as alterações desta negociação.' }}</p></div><a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.index') }}">Voltar ao quadro</a></div>
    <dl class="ft-opportunity-details">
        <div><dt>Contato</dt><dd>{{ $opportunity->contact?->name ?? 'Sem contato' }}</dd></div>
        <div><dt>Responsável</dt><dd>{{ $opportunity->owner?->name ?? 'Sem responsável' }}</dd></div>
        <div><dt>Etapa</dt><dd>{{ $opportunity->stage?->name ?? 'Sem etapa' }}</dd></div>
        <div><dt>Valor estimado</dt><dd>R$ {{ number_format($opportunity->estimated_value / 100, 2, ',', '.') }}</dd></div>
    </dl>
    <h2 class="ft-dashboard-title">Histórico de atividades</h2>
    <div class="ft-opportunity-activity">
    @forelse($activities as $activity)
        <article class="atende-summary-box">
            <strong>{{ ['created' => 'Oportunidade criada', 'stage_changed' => 'Etapa alterada'][$activity->type] ?? 'Oportunidade atualizada' }}</strong>
            <time>{{ $activity->occurred_at?->format('d/m/Y H:i:s') }}</time>
        </article>
    @empty
        <p class="ft-empty-inline">Nenhuma atividade registrada.</p>
    @endforelse
    </div>
    {{ $activities->links() }}
</div>
@endsection
