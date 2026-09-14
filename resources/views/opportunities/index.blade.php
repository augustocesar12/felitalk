@extends('layouts.portal')

@section('content')
<div class="container-erpro">
    <div class="page-header-erpro">
        <div><h1>Oportunidades</h1><p>Pipeline comercial genérico do FeliTalk.</p></div>
        @if(auth()->user()->hasGlobalManagementAccess())
            <a class="btn-erpro btn-secondary-erpro" href="{{ route('opportunities.pipelines.index') }}">Configurar pipelines</a>
        @endif
    </div>

    @forelse($pipelines as $pipeline)
        <section class="card-erpro" style="margin-bottom:20px;">
            <div class="card-header-erpro"><strong>{{ $pipeline->name }}</strong></div>
            <div style="display:grid;grid-template-columns:repeat({{ max(1, $pipeline->stages->count()) }},minmax(240px,1fr));gap:14px;overflow-x:auto;padding:16px;">
                @foreach($pipeline->stages as $stage)
                    <div style="min-width:240px;background:#f8fafc;border-radius:14px;padding:12px;">
                        <strong>{{ $stage->name }}</strong>
                        @foreach($pipeline->opportunities->where('pipeline_stage_id', $stage->id) as $opportunity)
                            <article class="atende-summary-box" style="margin-top:10px;">
                                <strong>{{ $opportunity->title }}</strong>
                                <span>{{ $opportunity->contact?->name ?: 'Sem contato' }}</span>
                                <span>{{ $opportunity->owner?->name ?: 'Sem responsável' }}</span>
                                <form method="POST" action="{{ route('opportunities.stage', $opportunity) }}">
                                    @csrf @method('PATCH')
                                    <select name="stage_id" onchange="this.form.submit()">
                                        @foreach($pipeline->stages as $targetStage)
                                            <option value="{{ $targetStage->id }}" @selected($targetStage->id === $stage->id)>{{ $targetStage->name }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </article>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
    @empty
        <div class="empty-state-erpro">Nenhum pipeline configurado.</div>
    @endforelse
</div>
@endsection
