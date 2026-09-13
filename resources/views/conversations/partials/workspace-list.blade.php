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
        <h1>Atendimentos</h1>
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
        <a href="{{ route('conversations.index', ['filter' => 'unread']) }}" class="{{ $workspaceFilter === 'unread' ? 'active' : '' }}">Nao lidos <span>{{ $workspaceStats['unread'] }}</span></a>
        <a href="{{ route('conversations.index', ['filter' => 'mine']) }}" class="{{ $workspaceFilter === 'mine' ? 'active' : '' }}">Meus <span>{{ $workspaceStats['mine'] }}</span></a>
        <a href="{{ route('conversations.index', ['filter' => 'waiting']) }}" class="{{ $workspaceFilter === 'waiting' ? 'active' : '' }}">Aguardando <span>{{ $workspaceStats['waiting'] }}</span></a>
    </nav>

    <div class="atende-conversation-list">
        @forelse($conversations as $item)
            @php
                $itemName = $item->origin === 'internal_portal'
                    ? ($item->subject ?: 'Solicitacao interna')
                    : ($item->contact?->name ?: $item->contact?->phone ?: 'Contato');
                $initials = collect(preg_split('/\s+/', trim($itemName)))
                    ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
                $timeLabel = $item->last_message_at?->isToday()
                    ? $item->last_message_at->format('H:i')
                    : ($item->last_message_at?->isYesterday() ? 'Ontem' : $item->last_message_at?->format('d/m'));
            @endphp
            <a href="{{ route('conversations.show', $item) }}" class="atende-conversation {{ (int) $activeConversationId === $item->id ? 'active' : '' }}">
                <span class="atende-avatar tone-{{ ($loop->index % 5) + 1 }}">{{ $initials ?: 'C' }}</span>
                <span class="atende-conversation-content">
                    <span class="atende-conversation-top">
                        <strong>{{ $itemName }}</strong>
                        <time class="{{ $item->unread_count ? 'new' : '' }}">{{ $timeLabel ?: '-' }}</time>
                    </span>
                    <span class="atende-conversation-preview">
                        <span>{{ $item->last_message ?: 'Sem mensagem' }}</span>
                        @if($item->unread_count)<b>{{ $item->unread_count }}</b>@endif
                    </span>
                    <span class="atende-mini-tag {{ $item->status === 'waiting' ? 'warning' : '' }}">
                        {{ $item->currentDepartment?->name ?? 'Triagem' }}
                        @if(! $item->assignedUser && $item->status !== 'closed') · sem responsavel @endif
                    </span>
                </span>
            </a>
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
