@extends('layouts.painel')
@section('title', 'Oportunidade')
@section('content')
<div class="container-erpro">
    <a href="{{ route('opportunities.index') }}">Voltar para oportunidades</a>
    <h1>{{ $opportunity->title }}</h1>
    <p>{{ $opportunity->description }}</p>
    <dl>
        <dt>Contato</dt><dd>{{ $opportunity->contact?->name ?? 'Sem contato' }}</dd>
        <dt>Responsável</dt><dd>{{ $opportunity->owner?->name ?? 'Sem responsável' }}</dd>
        <dt>Etapa</dt><dd>{{ $opportunity->stage?->name }}</dd>
        <dt>Valor estimado</dt><dd>R$ {{ number_format($opportunity->estimated_value / 100, 2, ',', '.') }}</dd>
    </dl>
    <h2>Histórico de atividades</h2>
    @forelse($activities as $activity)
        <article class="atende-summary-box">
            <strong>{{ ['created' => 'Oportunidade criada', 'stage_changed' => 'Etapa alterada'][$activity->type] ?? 'Oportunidade atualizada' }}</strong>
            <time>{{ $activity->occurred_at?->format('d/m/Y H:i:s') }}</time>
        </article>
    @empty
        <p>Nenhuma atividade registrada.</p>
    @endforelse
    {{ $activities->links() }}
</div>
@endsection
