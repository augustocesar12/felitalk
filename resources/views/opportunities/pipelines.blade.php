@extends('layouts.painel')
@section('title', 'Pipelines')
@section('content')
<div class="container-erpro ft-pipelines-page">
    <div class="page-header-erpro ft-page-heading"><div><h1>Pipelines</h1><p>Organize as negociações em processos e etapas.</p></div><a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.index') }}">Ver quadro</a></div>
    <div class="ft-help-card" role="note"><strong>Como funciona</strong><p>Um pipeline representa um processo. Cada etapa mostra o avanço da oportunidade; etapas ganhas e perdidas encerram a negociação. Inative processos ou etapas sem perder o histórico.</p></div>
    <section class="card-erpro ft-pipeline-card" aria-labelledby="new-pipeline-title">
        <h2 id="new-pipeline-title">Novo pipeline</h2>
        <form method="POST" action="{{ route('opportunities.pipelines.store') }}" class="ft-form-grid">@csrf
            <label>Nome<input class="form-control-erpro" name="name" value="{{ old('name') }}" required maxlength="255" placeholder="Ex.: Vendas"></label>
            <label>Descrição<input class="form-control-erpro" name="description" value="{{ old('description') }}" maxlength="2000" placeholder="Quando usar este processo"></label>
            <button class="btn-erpro btn-primary-erpro" type="submit">Criar pipeline</button>
        </form>
    </section>
    @forelse($pipelines as $pipeline)
        <section class="card-erpro ft-pipeline-card" aria-labelledby="pipeline-{{ $pipeline->id }}-title">
            <div class="ft-pipeline-heading"><div><h2 id="pipeline-{{ $pipeline->id }}-title">{{ $pipeline->name }}</h2><p>{{ $pipeline->description ?: 'Sem descrição' }}</p></div><span class="ft-state-badge {{ $pipeline->is_active ? 'is-active' : '' }}">{{ $pipeline->is_active ? 'Ativo' : 'Inativo' }}</span></div>
            <details class="ft-editor-details"><summary>Editar pipeline</summary>
                <form method="POST" action="{{ route('opportunities.pipelines.update', $pipeline) }}" class="ft-form-grid">@csrf @method('PUT')
                    <label>Nome<input class="form-control-erpro" name="name" value="{{ $pipeline->name }}" required maxlength="255"></label>
                    <label>Descrição<input class="form-control-erpro" name="description" value="{{ $pipeline->description }}" maxlength="2000"></label>
                    <label>Status<select class="form-control-erpro" name="is_active"><option value="1" @selected($pipeline->is_active)>Ativo</option><option value="0" @selected(!$pipeline->is_active)>Inativo</option></select></label>
                    <button class="btn-erpro btn-primary-erpro" type="submit">Salvar pipeline</button>
                </form>
            </details>
            <div class="ft-pipeline-section-heading"><h3>Etapas</h3><p>Defina a sequência usada no quadro de oportunidades.</p></div>
            @forelse($pipeline->stages as $stage)
                <details class="ft-stage-row"><summary><span class="ft-stage-order">{{ $loop->iteration }}</span><strong>{{ $stage->name }}</strong><span>{{ ['open' => 'Aberta', 'won' => 'Ganha', 'lost' => 'Perdida'][$stage->type] ?? $stage->type }} · {{ $stage->default_probability }}%</span><span class="ft-state-badge {{ $stage->is_active ? 'is-active' : '' }}">{{ $stage->is_active ? 'Ativa' : 'Inativa' }}</span></summary>
                    <form method="POST" action="{{ route('opportunities.pipelines.stages.update', [$pipeline, $stage]) }}" class="ft-form-grid">@csrf @method('PUT')
                        <label>Nome<input class="form-control-erpro" name="name" value="{{ $stage->name }}" required maxlength="255"></label>
                        <label>Tipo<select class="form-control-erpro" name="type"><option value="open" @selected($stage->type === 'open')>Aberta</option><option value="won" @selected($stage->type === 'won')>Ganha</option><option value="lost" @selected($stage->type === 'lost')>Perdida</option></select></label>
                        <label>Probabilidade (%)<input class="form-control-erpro" name="default_probability" value="{{ $stage->default_probability }}" type="number" min="0" max="100" required></label>
                        <label>Ordem<input class="form-control-erpro" name="sort_order" value="{{ $stage->sort_order }}" type="number" min="0" required></label>
                        <label>Status<select class="form-control-erpro" name="is_active"><option value="1" @selected($stage->is_active)>Ativa</option><option value="0" @selected(!$stage->is_active)>Inativa</option></select></label>
                        <button class="btn-erpro btn-primary-erpro" type="submit">Salvar etapa</button>
                    </form>
                    <p class="ft-field-help">Chave interna: <code>{{ $stage->key }}</code>. Identifica a etapa nas integrações e não muda com o nome.</p>
                </details>
            @empty <p class="ft-empty-inline">Adicione a primeira etapa para começar a usar este pipeline.</p> @endforelse
            <details class="ft-editor-details"><summary>Adicionar etapa</summary><p class="ft-field-help">Use uma chave curta e estável, sem espaços, para identificar a etapa nas integrações.</p>
                <form method="POST" action="{{ route('opportunities.pipelines.stages.store', $pipeline) }}" class="ft-form-grid">@csrf
                    <label>Nome<input class="form-control-erpro" name="name" required maxlength="255" placeholder="Ex.: Proposta enviada"></label>
                    <label>Chave interna<input class="form-control-erpro" name="key" required maxlength="80" pattern="[A-Za-z0-9_-]+" placeholder="proposta_enviada"></label>
                    <label>Tipo<select class="form-control-erpro" name="type"><option value="open">Aberta</option><option value="won">Ganha</option><option value="lost">Perdida</option></select></label>
                    <label>Probabilidade (%)<input class="form-control-erpro" name="default_probability" type="number" min="0" max="100" value="0" required></label>
                    <button class="btn-erpro btn-primary-erpro" type="submit">Adicionar etapa</button>
                </form>
            </details>
        </section>
    @empty <div class="ft-empty-state"><strong>Nenhum pipeline criado</strong><p>Crie um processo acima e adicione suas etapas para começar.</p></div> @endforelse
</div>
@endsection
