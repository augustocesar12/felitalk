@php
    $activeConversationId = $activeConversationId ?? null;
    $canStartConversation = $canStartConversation ?? false;
    $workspaceStats = $workspaceStats ?? [
        'all' => $conversations->count(),
        'unread' => $conversations->sum('unread_count'),
        'mine' => $conversations->where('assigned_user_id', auth()->id())->count(),
        'waiting' => $conversations->where('status', 'waiting')->count(),
        'followed' => $conversations->filter(fn ($conversation) => (bool) ($conversation->is_followed ?? false))->count(),
    ];
    $workspaceFilter = $filter ?? 'all';
    $workspaceDepartmentId = $departmentId ?? request()->integer('department_id');
    $workspaceQuery = array_filter(['search' => $search ?? '', 'department_id' => $workspaceDepartmentId], static fn ($value) => $value !== '' && $value !== null && $value !== 0);
    $workspaceSettingsUrl = auth()->user()?->canManageCompanySettings()
        ? route('settings.organization.edit')
        : (auth()->user()?->canManageDepartmentVariables() ? route('settings.departments.index') : null);
    $conversationListInfinite = $conversationListInfinite ?? false;
    $conversationListNextPage = $conversationListInfinite && method_exists($conversations, 'hasMorePages') && $conversations->hasMorePages()
        ? $conversations->currentPage() + 1
        : null;
    $conversationListLast = $conversationListInfinite ? $conversations->last() : null;
@endphp

<section class="atende-inbox" aria-label="Lista de atendimentos">
    <header class="atende-inbox-header">
        <div>
            <h1>Atendimentos</h1>
            <span id="realtimeStatus" class="atende-realtime-status" role="status" aria-live="polite">Sincronizando…</span>
        </div>
        <div class="atende-header-actions">
            @if(request()->routeIs('conversations.index'))
                @include('layouts.partials.notifications-menu')
            @endif
            @if($canStartConversation)
                <button type="button" class="atende-icon-button" data-bs-toggle="modal" data-bs-target="#startConversationModal" aria-label="Novo atendimento" title="Novo atendimento">
                    <i class="bi bi-plus-lg"></i>
                </button>
            @else
                <a href="{{ route('conversations.index') }}" class="atende-icon-button" aria-label="Ver todos os atendimentos" title="Ver todos os atendimentos">
                    <i class="bi bi-plus-lg"></i>
                </a>
            @endif
            @if($workspaceSettingsUrl)
                <a href="{{ $workspaceSettingsUrl }}" class="atende-icon-button" aria-label="Abrir configurações" title="Configurações"><i class="bi bi-gear"></i></a>
            @endif
        </div>
    </header>

    <form method="GET" action="{{ route('conversations.index') }}" class="atende-inbox-search" role="search" data-conversation-search>
        <input type="hidden" name="filter" value="{{ $workspaceFilter }}">
        @if($workspaceDepartmentId)<input type="hidden" name="department_id" value="{{ $workspaceDepartmentId }}">@endif
        <label for="conversationSearch">
            <i class="bi bi-search"></i>
            <span class="visually-hidden">Buscar contato ou mensagem</span>
            <input id="conversationSearch" type="search" name="search" value="{{ $search ?? '' }}" placeholder="Buscar contato ou mensagem" autocomplete="off">
        </label>
        @if(filled($search ?? ''))<a class="atende-search-clear" href="{{ route('conversations.index', ['filter' => $workspaceFilter, 'department_id' => $workspaceDepartmentId]) }}" aria-label="Limpar busca">Limpar</a>@endif
        <button type="submit" aria-label="Aplicar busca" title="Aplicar busca"><i class="bi bi-filter"></i></button>
    </form>
    @php($resultCount = method_exists($conversations, 'total') ? $conversations->total() : $conversations->count())
    <p class="atende-result-count" role="status">{{ $resultCount }} {{ $resultCount === 1 ? 'atendimento encontrado' : 'atendimentos encontrados' }}</p>

    <nav class="atende-filter-row" aria-label="Filtros de atendimento">
        <a href="{{ route('conversations.index', $workspaceQuery + ['filter' => 'all']) }}" class="{{ $workspaceFilter === 'all' ? 'active' : '' }}">Todos <span>{{ $workspaceStats['all'] }}</span></a>
        <a href="{{ route('conversations.index', $workspaceQuery + ['filter' => 'unread']) }}" data-filter-count="unread" class="{{ $workspaceFilter === 'unread' ? 'active' : '' }}">Não lidos <span>{{ $workspaceStats['unread'] }}</span></a>
        <a href="{{ route('conversations.index', $workspaceQuery + ['filter' => 'mine']) }}" class="{{ $workspaceFilter === 'mine' ? 'active' : '' }}">Meus <span>{{ $workspaceStats['mine'] }}</span></a>
        <a href="{{ route('conversations.index', $workspaceQuery + ['filter' => 'waiting']) }}" class="{{ $workspaceFilter === 'waiting' ? 'active' : '' }}">Aguardando <span>{{ $workspaceStats['waiting'] }}</span></a>
        <a href="{{ route('conversations.index', $workspaceQuery + ['filter' => 'followed']) }}" class="{{ $workspaceFilter === 'followed' ? 'active' : '' }}"><i class="bi bi-star-fill"></i> Acompanhando <span>{{ $workspaceStats['followed'] ?? 0 }}</span></a>
    </nav>

    <details class="ft-inbox-advanced" @if($workspaceDepartmentId || !in_array($workspaceFilter, ['all', 'unread', 'mine', 'waiting', 'followed'], true)) open @endif>
        <summary><i class="bi bi-sliders" aria-hidden="true"></i> Mais filtros @if($workspaceDepartmentId || !in_array($workspaceFilter, ['all', 'unread', 'mine', 'waiting', 'followed'], true))<span>Aplicados</span>@endif</summary>
        <form method="GET" action="{{ route('conversations.index') }}">
            @if(filled($search ?? ''))<input type="hidden" name="search" value="{{ $search }}">@endif
            <label for="conversationAdvancedFilter">Situação
                <select id="conversationAdvancedFilter" name="filter" class="form-control-erpro">
                    @foreach(['all' => 'Todos', 'open' => 'Em andamento', 'waiting' => 'Aguardando', 'followed' => 'Acompanhando', 'unassigned' => 'Sem responsável', 'closed' => 'Encerrados', 'internal' => 'Internos', 'external' => 'WhatsApp', 'tickets' => 'Chamados', 'outside_hours' => 'Fora do horário'] as $value => $label)
                        <option value="{{ $value }}" @selected($workspaceFilter === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label for="conversationAdvancedDepartment">Departamento
                <select id="conversationAdvancedDepartment" name="department_id" class="form-control-erpro">
                    <option value="">Todos os departamentos</option>
                    @foreach($departments ?? [] as $department)
                        <option value="{{ $department->id }}" @selected((int) $workspaceDepartmentId === (int) $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
            </label>
            <div class="ft-inbox-advanced-actions"><a href="{{ route('conversations.index') }}">Limpar filtros</a><button type="submit" class="btn-primary-erpro">Aplicar filtros</button></div>
        </form>
    </details>

    @if(($deletedSearchResults ?? collect())->isNotEmpty())
        <div class="atende-deleted-search-results">
            <div class="atende-deleted-search-heading">
                <span><i class="bi bi-trash3" aria-hidden="true"></i> Atendimentos excluídos</span>
                <a href="{{ route('conversations.deleted', ['search' => $search]) }}">Ver todos</a>
            </div>
            @foreach($deletedSearchResults as $deletedItem)
                <a href="{{ route('conversations.deleted', ['search' => $search]) }}" class="atende-deleted-search-item">
                    <strong>{{ $deletedItem->contact?->name ?: ($deletedItem->subject ?: $deletedItem->contact?->phone ?: 'Contato') }}</strong>
                    <span>{{ $deletedItem->contact?->phone ?: 'Atendimento interno' }} · Excluído em {{ $deletedItem->deleted_at?->format('d/m/Y H:i') }}</span>
                </a>
            @endforeach
        </div>
    @endif
    <div class="atende-conversation-list" data-empty-label="Nenhum atendimento" data-infinite="{{ $conversationListInfinite ? '1' : '0' }}" data-next-page="{{ $conversationListNextPage }}" data-next-before-id="{{ $conversationListNextPage ? $conversationListLast?->id : '' }}" data-next-before-at="{{ $conversationListNextPage ? $conversationListLast?->last_message_at?->format('Y-m-d H:i:s') : '' }}">
        @forelse($conversations as $item)
            @include('conversations.partials.conversation-item', ['toneIndex' => ($loop->index % 5) + 1])
        @empty
            <div class="atende-empty-list">
                <i class="bi bi-chat-square-text"></i>
                <strong>Nenhum atendimento</strong>
                <span>{{ filled($search ?? '') || $workspaceFilter !== 'all' ? 'Experimente limpar a busca ou escolher outro filtro.' : 'As novas conversas aparecerão aqui.' }}</span>
            </div>
        @endforelse
    </div>

    @if($conversationListInfinite)
        <button type="button" class="atende-load-more-conversations" data-load-more-conversations @if(! $conversationListNextPage) hidden @endif>
            <i class="bi bi-arrow-down-circle"></i> Carregar mais conversas
        </button>
    @endif
    @if(! $conversationListInfinite && method_exists($conversations, 'links'))
        <div class="atende-inbox-pagination">{{ $conversations->onEachSide(0)->links() }}</div>
    @endif
</section>
<script>
(() => {
    const form = document.querySelector('[data-conversation-search]');
    const input = form?.querySelector('input[type="search"]');
    const count = document.querySelector('.atende-result-count');
    if (!form || !input) return;
    let timer;
    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => {
            if (count) count.textContent = 'Buscando atendimentos…';
            form.requestSubmit();
        }, 400);
    });
    form.addEventListener('submit', () => {
        window.clearTimeout(timer);
        form.setAttribute('aria-busy', 'true');
        if (count) count.textContent = 'Buscando atendimentos…';
    });
})();
</script>
