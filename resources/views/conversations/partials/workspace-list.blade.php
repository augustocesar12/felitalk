@php
    $activeConversationId = $activeConversationId ?? null;
    $canStartConversation = $canStartConversation ?? false;
    $workspaceStats = $workspaceStats ?? [
        'all' => $conversations->count(),
        'unread' => $conversations->sum('unread_count'),
        'mine' => $conversations->where('assigned_user_id', auth()->id())->count(),
        'waiting' => $conversations->where('status', 'waiting')->count(),
    ];
    $workspaceFilter = $filter ?? 'all';
@endphp

<section class="atende-inbox" aria-label="Lista de atendimentos">
    <header class="atende-inbox-header">
        <div>
            <h1>Atendimentos</h1>
            <span id="realtimeStatus" class="atende-realtime-status" role="status" aria-live="polite">Sincronizando…</span>
        </div>
        <div class="atende-header-actions">
            @if($canStartConversation)
                <button type="button" class="atende-icon-button" data-bs-toggle="modal" data-bs-target="#startConversationModal" aria-label="Novo atendimento" title="Novo atendimento">
                    <i class="bi bi-plus-lg"></i>
                </button>
            @else
                <a href="{{ route('conversations.index') }}" class="atende-icon-button" aria-label="Ver todos os atendimentos" title="Ver todos os atendimentos">
                    <i class="bi bi-plus-lg"></i>
                </a>
            @endif
            <button type="button" class="atende-icon-button" aria-label="Mais opcoes" title="Mais opcoes"><i class="bi bi-three-dots"></i></button>
        </div>
    </header>

    <form method="GET" action="{{ route('conversations.index') }}" class="atende-inbox-search">
        <label>
            <i class="bi bi-search"></i>
            <input type="search" name="search" value="{{ $search ?? '' }}" placeholder="Buscar contato ou mensagem" autocomplete="off">
        </label>
        <button type="submit" aria-label="Aplicar busca" title="Aplicar busca"><i class="bi bi-filter"></i></button>
    </form>

    <nav class="atende-filter-row" aria-label="Filtros de atendimento">
        <a href="{{ route('conversations.index') }}" class="{{ $workspaceFilter === 'all' ? 'active' : '' }}">Todos <span>{{ $workspaceStats['all'] }}</span></a>
        <a href="{{ route('conversations.index', ['filter' => 'unread']) }}" data-filter-count="unread" class="{{ $workspaceFilter === 'unread' ? 'active' : '' }}">Nao lidos <span>{{ $workspaceStats['unread'] }}</span></a>
        <a href="{{ route('conversations.index', ['filter' => 'mine']) }}" class="{{ $workspaceFilter === 'mine' ? 'active' : '' }}">Meus <span>{{ $workspaceStats['mine'] }}</span></a>
        <a href="{{ route('conversations.index', ['filter' => 'waiting']) }}" class="{{ $workspaceFilter === 'waiting' ? 'active' : '' }}">Aguardando <span>{{ $workspaceStats['waiting'] }}</span></a>
    </nav>

    <div class="atende-conversation-list" data-empty-label="Nenhum atendimento">
        @forelse($conversations as $item)
            @include('conversations.partials.conversation-item', ['toneIndex' => ($loop->index % 5) + 1])
        @empty
            <div class="atende-empty-list">
                <i class="bi bi-chat-square-text"></i>
                <strong>Nenhum atendimento</strong>
                <span>Ajuste a busca ou os filtros.</span>
            </div>
        @endforelse
    </div>

    @if(method_exists($conversations, 'links'))
        <div class="atende-inbox-pagination">{{ $conversations->onEachSide(0)->links() }}</div>
    @endif
</section>
