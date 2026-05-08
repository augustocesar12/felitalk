@extends('layouts.painel')
@section('title', 'Central WhatsApp')

@section('content')
<div class="page-header">
    <div>
        <h1>Central de Atendimento</h1>
        <p>Atendimentos recebidos pelo WhatsApp, organizados por departamento.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        @auth
            @if(! auth()->user()->isViewer())
                <a href="{{ route('internal-requests.create') }}" class="btn-primary-erpro">
                    <i class="bi bi-building-add"></i> Nova solicitacao interna
                </a>
            @endif
        @endauth
        <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-clockwise"></i> Atualizar
        </a>
    </div>
</div>

<div id="conversationStats">
    @include('conversations.partials.stats-cards')
</div>

<div id="myConversationsBlock">
    @include('conversations.partials.my-conversations')
</div>

<div class="erpro-card mb-3">
    <form method="GET" action="{{ route('conversations.index') }}" class="row g-3 align-items-end">
        <div class="col-md-4">
            <label class="form-label-erpro">Buscar</label>
            <input type="text" name="search" value="{{ $search }}" class="form-control-erpro" placeholder="Nome, telefone ou ultima mensagem">
        </div>
        <div class="col-md-3">
            <label class="form-label-erpro">Filtro</label>
            <select name="filter" class="form-control-erpro">
                <option value="all" @selected($filter === 'all')>Todos</option>
                <option value="mine" @selected($filter === 'mine')>Meus atendimentos</option>
                <option value="waiting" @selected($filter === 'waiting')>Aguardando</option>
                <option value="open" @selected($filter === 'open')>Abertas</option>
                <option value="closed" @selected($filter === 'closed')>Encerradas</option>
                <option value="internal" @selected($filter === 'internal')>Interno portal</option>
                <option value="external" @selected($filter === 'external')>Externo</option>
                <option value="tickets" @selected($filter === 'tickets')>Chamados / tickets</option>
                <option value="unassigned" @selected($filter === 'unassigned')>Sem responsavel</option>
                <option value="outside_hours" @selected($filter === 'outside_hours')>Fora do horario</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label-erpro">Departamento</label>
            <select name="department_id" class="form-control-erpro">
                <option value="">Todos</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((int) $departmentId === $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn-primary-erpro w-100 justify-content-center">
                <i class="bi bi-search"></i> Filtrar
            </button>
        </div>
    </form>
</div>

<div id="conversationListBlock">
    @include('conversations.partials.conversation-list', ['conversations' => $conversations])
</div>
@endsection

@push('scripts')
<script>
    const refreshUrl = new URL(@json(route('conversations.refresh')), window.location.origin);
    const currentParams = new URLSearchParams(window.location.search);
    const statsBlock = document.getElementById('conversationStats');
    const mineBlock = document.getElementById('myConversationsBlock');
    const listBlock = document.getElementById('conversationListBlock');

    currentParams.forEach((value, key) => refreshUrl.searchParams.set(key, value));

    function initializeErproDatatables(scope = document) {
        if (!window.jQuery || !jQuery.fn.DataTable) return;

        jQuery(scope).find('.js-erpro-datatable').each(function () {
            if (!jQuery.fn.DataTable.isDataTable(this)) {
                jQuery(this).DataTable({
                    paging: false,
                    info: false,
                    searching: false,
                    responsive: true,
                    language: window.DataTablePtBR || {},
                    order: [],
                    columnDefs: [
                        { orderable: false, targets: 'no-sort' }
                    ]
                });
            }
        });

        initializeErproSelect2(scope);
    }

    async function refreshConversationIndex() {
        if (document.hidden) return;

        try {
            const response = await fetch(refreshUrl.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) return;

            const data = await response.json();

            if (statsBlock && data.stats_html) statsBlock.innerHTML = data.stats_html;
            if (mineBlock && data.mine_html) mineBlock.innerHTML = data.mine_html;
            if (listBlock && data.list_html) {
                listBlock.innerHTML = data.list_html;
                initializeErproDatatables(listBlock);
            }
        } catch (error) {
            console.debug('Nao foi possivel atualizar a lista de atendimentos agora.', error);
        }
    }

    setInterval(refreshConversationIndex, 5000);
</script>
@endpush
