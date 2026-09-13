<div class="conversation-stat-strip" aria-label="Resumo dos atendimentos">
    <a href="{{ route('conversations.index', ['filter' => 'waiting']) }}" class="conversation-stat is-warning">
        <i class="bi bi-hourglass-split"></i><span>Aguardando</span><strong>{{ $stats['waiting'] }}</strong>
    </a>
    <a href="{{ route('conversations.index', ['filter' => 'open']) }}" class="conversation-stat is-primary">
        <i class="bi bi-chat-dots"></i><span>Abertas</span><strong>{{ $stats['open'] }}</strong>
    </a>
    <div class="conversation-stat is-danger">
        <i class="bi bi-envelope-exclamation"></i><span>Nao lidas</span><strong>{{ $stats['unread'] }}</strong>
    </div>
    <a href="{{ route('conversations.index', ['filter' => 'mine']) }}" class="conversation-stat is-success">
        <i class="bi bi-person-check"></i><span>Meus atendimentos</span><strong>{{ $stats['mine'] }}</strong>
    </a>
    <a href="{{ route('conversations.index', ['filter' => 'unassigned']) }}" class="conversation-stat">
        <i class="bi bi-person-dash"></i><span>Sem responsavel</span><strong>{{ $stats['unassigned'] }}</strong>
    </a>
    <a href="{{ route('conversations.index', ['filter' => 'outside_hours']) }}" class="conversation-stat">
        <i class="bi bi-clock-history"></i><span>Fora do horario</span><strong>{{ $stats['outside_hours'] }}</strong>
    </a>
    @if(auth()->user()->hasFeature('internal_requests'))
        <a href="{{ route('conversations.index', ['filter' => 'internal']) }}" class="conversation-stat">
            <i class="bi bi-building"></i><span>Interno portal</span><strong>{{ $stats['internal'] }}</strong>
        </a>
    @endif
    @if(auth()->user()->hasFeature('tickets'))
        <a href="{{ route('conversations.index', ['filter' => 'tickets']) }}" class="conversation-stat">
            <i class="bi bi-life-preserver"></i><span>Tickets</span><strong>{{ $stats['tickets'] }}</strong>
        </a>
    @endif
</div>
