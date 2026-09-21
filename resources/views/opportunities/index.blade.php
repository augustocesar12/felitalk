@extends('layouts.painel')

@section('content')
<div class="container-erpro">
    <div class="page-header-erpro">
        <div><h1>Oportunidades</h1><p>Acompanhe cada negociação por etapa.</p><span id="kanbanFeedback" role="status" aria-live="polite"></span></div>
        <a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.index', ['view' => 'list']) }}">Ver em lista</a>
        @if(auth()->user()->hasGlobalManagementAccess())
            <a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.pipelines.index') }}">Configurar pipelines</a>
        @endif
    </div>

    @forelse($pipelines as $pipeline)
        <section class="card-erpro" style="margin-bottom:20px;">
            <div class="card-header-erpro"><strong>{{ $pipeline->name }}</strong></div>
            <p class="ft-kanban-help">{{ $pipeline->description ?: 'Arraste os cartões ou escolha uma etapa no próprio cartão para avançar a negociação.' }}</p>
            <div class="ft-kanban-board">
                @foreach($pipeline->stages as $stage)
                    <div class="ft-kanban-column" data-kanban-stage="{{ $stage->id }}" data-pipeline="{{ $pipeline->id }}">
                        <div class="ft-kanban-column-heading"><strong>{{ $stage->name }}</strong><span>{{ $pipeline->opportunities->where('pipeline_stage_id', $stage->id)->count() }}</span></div>
                        @foreach($pipeline->opportunities->where('pipeline_stage_id', $stage->id) as $opportunity)
                            <article class="atende-summary-box ft-kanban-card" data-opportunity="{{ $opportunity->id }}" draggable="{{ auth()->user()->isViewer() ? 'false' : 'true' }}">
                                <strong><a href="{{ route('opportunities.show', $opportunity) }}">{{ $opportunity->title }}</a></strong>
                                <span>{{ $opportunity->contact?->name ?: 'Sem contato' }}</span>
                                <span>{{ $opportunity->owner?->name ?: 'Sem responsável' }}</span>
                                <form method="POST" action="{{ route('opportunities.stage', $opportunity) }}">
                                    @csrf @method('PATCH')
                                    <label>Etapa<select class="form-control-erpro" name="stage_id" aria-label="Etapa da oportunidade {{ $opportunity->title }}" @disabled(auth()->user()->isViewer())>
                                        @foreach($pipeline->stages as $targetStage)
                                            <option value="{{ $targetStage->id }}" @selected($targetStage->id === $stage->id)>{{ $targetStage->name }}</option>
                                        @endforeach
                                    </select></label>
                                </form>
                            </article>
                        @endforeach
                        @if($pipeline->opportunities->where('pipeline_stage_id', $stage->id)->isEmpty())<p class="ft-kanban-empty">Sem oportunidades nesta etapa.</p>@endif
                    </div>
                @endforeach
            </div>
        </section>
    @empty
        <div class="ft-empty-state"><strong>Nenhum pipeline ativo</strong><p>Configure um pipeline e adicione etapas para organizar as oportunidades.</p>@if(auth()->user()->hasGlobalManagementAccess())<a class="btn-erpro btn-primary-erpro" href="{{ route('opportunities.pipelines.index') }}">Configurar pipelines</a>@endif</div>
    @endforelse
</div>
@endsection

@push('scripts')
<script>
(() => {
    let dragged = null;
    const feedback = document.getElementById('kanbanFeedback');
    function refreshCounts() {
        document.querySelectorAll('[data-kanban-stage]').forEach(stage => {
            const count = stage.querySelector('.ft-kanban-column-heading span');
            if (count) count.textContent = stage.querySelectorAll('[data-opportunity]').length;
            const empty = stage.querySelector('.ft-kanban-empty');
            if (empty) empty.hidden = stage.querySelectorAll('[data-opportunity]').length > 0;
        });
    }
    function move(card, target) {
        if (card.dataset.pending || !target) return;
        const source = card.closest('[data-kanban-stage]');
        const select = card.querySelector('[name="stage_id"]');
        if (source === target || source.dataset.pipeline !== target.dataset.pipeline) return;
        const next = card.nextSibling;
        card.dataset.pending = 'true';
        card.draggable = false;
        select.disabled = true;
        target.append(card);
        select.value = target.dataset.kanbanStage;
        refreshCounts();
        $.ajax({
            url: card.querySelector('form').action, method: 'PATCH', dataType: 'json', timeout: 10000,
            headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            data: { stage_id: target.dataset.kanbanStage, expected_stage_id: source.dataset.kanbanStage },
        }).done(() => {
            feedback.textContent = 'Etapa atualizada.';
        }).fail((xhr) => {
            source.insertBefore(card, next?.parentNode === source ? next : null);
            select.value = source.dataset.kanbanStage;
            refreshCounts();
            feedback.textContent = xhr.status === 409
                ? 'A oportunidade mudou em outra sessão. Atualize o quadro.'
                : 'Não foi possível confirmar a alteração. Atualize o quadro antes de tentar novamente.';
        }).always(() => {
            delete card.dataset.pending;
            card.draggable = card.dataset.canDrag === 'true';
            select.disabled = card.dataset.canDrag !== 'true';
        });
    }
    document.querySelectorAll('[data-opportunity]').forEach(card => {
        card.dataset.canDrag = card.draggable ? 'true' : 'false';
        card.addEventListener('dragstart', event => {
            if (card.dataset.pending || card.draggable === false) { event.preventDefault(); return; }
            dragged = card;
            event.dataTransfer.setData('text/plain', card.dataset.opportunity);
        });
        card.addEventListener('dragend', () => { dragged = null; });
        card.querySelector('select').addEventListener('change', event => {
            move(card, document.querySelector(`[data-kanban-stage="${event.target.value}"]`));
        });
        card.querySelector('form').addEventListener('submit', event => event.preventDefault());
    });
    document.querySelectorAll('[data-kanban-stage]').forEach(stage => {
        stage.addEventListener('dragover', event => event.preventDefault());
        stage.addEventListener('drop', event => { event.preventDefault(); if (dragged) move(dragged, stage); });
    });
})();
</script>
@endpush
