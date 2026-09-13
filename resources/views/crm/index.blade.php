@extends('layouts.painel')
@section('title', 'CRM')
@section('body-class', 'crm-workspace')

@section('content')
<div class="crm-page-head">
    <div>
        <div class="crm-eyebrow">Relacionamento e matriculas</div>
        <span class="visually-hidden">CRM de oportunidades</span>
        <h1>CRM de matriculas</h1>
        <p>Oportunidades criadas a partir das conversas e dos canais de captacao da escola.</p>
    </div>
    <div class="crm-page-actions">
        <span class="crm-plan-context">Plano {{ auth()->user()->organization?->planLabel() }}</span>
        @unless(auth()->user()->isViewer())
            <button type="button" class="btn-primary-erpro" data-bs-toggle="modal" data-bs-target="#newOpportunityModal">
                <i class="bi bi-plus-lg"></i> Nova oportunidade
            </button>
        @endunless
    </div>
</div>

<div class="crm-kpi-grid">
    <div class="crm-kpi"><span>Pipeline aberto</span><strong>{{ \App\Support\BrazilianMoney::format($pipelineValue) }}</strong><small>Valor potencial em negociacao</small></div>
    <div class="crm-kpi"><span>Oportunidades</span><strong>{{ $totalCount }}</strong><small>{{ $dueTodayCount }} com acao prevista para hoje</small></div>
    <div class="crm-kpi"><span>Conversao</span><strong>{{ $conversionRate }}%</strong><small>Proporcao concluida no filtro atual</small></div>
</div>

<form method="GET" action="{{ route('crm.index') }}" class="crm-toolbar-card">
    <div class="crm-search-field"><i class="bi bi-search"></i><input type="search" name="search" value="{{ $search }}" placeholder="Buscar oportunidade, contato ou telefone"></div>
    <select name="owner_id" class="form-control-erpro">
        <option value="">Todos os responsaveis</option>
        @foreach($users as $user)
            <option value="{{ $user->id }}" @selected((int) $ownerId === $user->id)>{{ $user->name }}</option>
        @endforeach
    </select>
    <button class="btn-outline-erpro" type="submit"><i class="bi bi-funnel"></i> Aplicar</button>
    @if($search !== '' || $ownerId)
        <a href="{{ route('crm.index') }}" class="btn-outline-erpro">Limpar</a>
    @endif
</form>

<div class="crm-pipeline" aria-label="Funil de oportunidades">
    @foreach($stageOptions as $stage => $stageLabel)
        @php
            $stageOpportunities = $opportunitiesByStage->get($stage, collect());
            $stageValue = $stageOpportunities->sum('value');
        @endphp
        <section class="crm-stage crm-stage-{{ $stage }}">
            <header class="crm-stage-head">
                <div><i></i><strong>{{ $stageLabel }}</strong><span>{{ $stageOpportunities->count() }}</span></div>
                <small>{{ \App\Support\BrazilianMoney::format($stageValue) }}</small>
            </header>
            <div class="crm-stage-list">
                @forelse($stageOpportunities as $opportunity)
                    <article class="crm-deal-card">
                        <div class="crm-deal-top">
                            <div>
                                <strong>{{ $opportunity->title }}</strong>
                                <span>{{ $opportunity->contact?->name ?? 'Contato nao vinculado' }}@if($opportunity->source) · {{ $opportunity->source }}@endif</span>
                            </div>
                            <span class="crm-probability">{{ $opportunity->probability }}%</span>
                        </div>
                        <div class="crm-deal-value">{{ \App\Support\BrazilianMoney::format($opportunity->value) }}</div>
                        @if($opportunity->next_action || $opportunity->next_action_at)
                            <div class="crm-next-action {{ $opportunity->next_action_at?->isPast() && ! $opportunity->next_action_at?->isToday() ? 'is-overdue' : '' }}">
                                <i class="bi bi-calendar3"></i>
                                <span>{{ $opportunity->next_action ?: 'Proxima acao' }}@if($opportunity->next_action_at) · {{ $opportunity->next_action_at->format('d/m H:i') }}@endif</span>
                            </div>
                        @endif
                        <div class="crm-deal-footer">
                            @if($opportunity->conversation_id)
                                <a href="{{ route('conversations.show', $opportunity->conversation_id) }}" title="Abrir conversa"><i class="bi bi-whatsapp"></i></a>
                            @else
                                <span></span>
                            @endif
                            <span class="crm-owner-avatar" title="{{ $opportunity->assignedUser?->name ?? 'Sem responsavel' }}">
                                {{ strtoupper(substr($opportunity->assignedUser?->name ?? '?', 0, 2)) }}
                            </span>
                        </div>
                        @unless(auth()->user()->isViewer())
                            <form method="POST" action="{{ route('crm.opportunities.stage', $opportunity) }}" class="crm-stage-form">
                                @csrf
                                @method('PATCH')
                                <select name="stage" aria-label="Alterar etapa" onchange="this.form.submit()">
                                    @foreach($stageOptions as $stageOption => $optionLabel)
                                        <option value="{{ $stageOption }}" @selected($opportunity->stage === $stageOption)>{{ $optionLabel }}</option>
                                    @endforeach
                                </select>
                            </form>
                        @endunless
                    </article>
                @empty
                    <div class="crm-stage-empty"><i class="bi bi-inbox"></i><span>Nenhuma oportunidade nesta etapa.</span></div>
                @endforelse
            </div>
        </section>
    @endforeach
</div>

@unless(auth()->user()->isViewer())
<div class="modal fade" id="newOpportunityModal" tabindex="-1" aria-labelledby="newOpportunityModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div><h5 class="modal-title" id="newOpportunityModalLabel">Nova oportunidade</h5><div class="modal-subtitle">Registre somente o necessario; o restante pode vir da conversa.</div></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form method="POST" action="{{ route('crm.opportunities.store') }}">
                @csrf
                <div class="modal-body"><div class="row g-3">
                    <div class="col-md-8"><label class="form-label-erpro">Oportunidade</label><input name="title" class="form-control-erpro" value="{{ old('title') }}" placeholder="Ex.: Matricula 2027 - Ensino Medio" required></div>
                    <div class="col-md-4"><label class="form-label-erpro">Valor estimado</label><input name="value" class="form-control-erpro" value="{{ old('value') }}" placeholder="8.400,00"></div>
                    <div class="col-md-6"><label class="form-label-erpro">Contato</label><select name="contact_id" class="form-control-erpro"><option value="">Selecione</option>@foreach($contacts as $contact)<option value="{{ $contact->id }}">{{ $contact->name }} · {{ $contact->phone }}</option>@endforeach</select></div>
                    <div class="col-md-3"><label class="form-label-erpro">Etapa inicial</label><select name="stage" class="form-control-erpro">@foreach($stageOptions as $stage => $label)<option value="{{ $stage }}">{{ $label }}</option>@endforeach</select></div>
                    <div class="col-md-3"><label class="form-label-erpro">Origem</label><input name="source" class="form-control-erpro" value="{{ old('source', 'WhatsApp') }}" placeholder="WhatsApp"></div>
                    <div class="col-md-6"><label class="form-label-erpro">Responsavel</label><select name="assigned_user_id" class="form-control-erpro"><option value="">Eu mesmo</option>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</select></div>
                    <div class="col-md-6"><label class="form-label-erpro">Proxima acao</label><input name="next_action" class="form-control-erpro" value="{{ old('next_action') }}" placeholder="Ex.: Retornar sobre a proposta"></div>
                    <div class="col-md-6"><label class="form-label-erpro">Quando</label><input type="datetime-local" name="next_action_at" class="form-control-erpro" value="{{ old('next_action_at') }}"></div>
                    <div class="col-md-6"><label class="form-label-erpro">Probabilidade</label><input type="number" min="0" max="100" name="probability" class="form-control-erpro" value="{{ old('probability', 10) }}"></div>
                    <div class="col-12"><label class="form-label-erpro">Observacoes</label><textarea name="notes" rows="3" class="form-control-erpro">{{ old('notes') }}</textarea></div>
                </div></div>
                <div class="modal-footer"><button type="button" class="btn-outline-erpro" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn-primary-erpro"><i class="bi bi-plus-lg"></i> Criar oportunidade</button></div>
            </form>
        </div>
    </div>
</div>
@endunless
@endsection

@push('scripts')
@if($errors->any())
<script>window.addEventListener('load', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('newOpportunityModal'))?.show());</script>
@endif
@endpush
