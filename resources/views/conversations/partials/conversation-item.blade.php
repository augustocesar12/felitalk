@php
    $toneIndex = $toneIndex ?? (($item->id - 1) % 5) + 1;
    $itemName = $item->origin === 'internal_portal'
        ? ($item->subject ?: 'Solicitacao interna')
        : ($item->contact?->name ?: $item->contact?->phone ?: 'Contato');
    $initials = collect(preg_split('/\s+/', trim($itemName)))
        ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    $timeLabel = $item->last_message_at?->isToday()
        ? $item->last_message_at->format('H:i')
        : ($item->last_message_at?->isYesterday() ? 'Ontem' : $item->last_message_at?->format('d/m'));
@endphp
<a href="{{ route('conversations.show', $item) }}"
   class="atende-conversation {{ (int) ($activeConversationId ?? 0) === $item->id ? 'active' : '' }} {{ $item->unread_count ? 'is-unread' : '' }} {{ ($item->is_followed ?? false) ? 'is-followed' : '' }}"
   @if((int) ($activeConversationId ?? 0) === $item->id) aria-current="page" @endif
   data-conversation-id="{{ $item->id }}"
   data-unread-count="{{ (int) $item->unread_count }}"
   data-sort-key="{{ $item->last_message_at?->getTimestampMs() ?? $item->id }}">
    <span class="atende-avatar tone-{{ $toneIndex }}">{{ $initials ?: 'C' }}</span>
    <span class="atende-conversation-content">
        <span class="atende-conversation-top">
            <strong>{{ $itemName }}</strong>
            @if($item->is_followed ?? false)<i class="bi bi-star-fill atende-follow-star" aria-label="Em acompanhamento" title="Em acompanhamento"></i>@endif
            <time class="{{ $item->unread_count ? 'new' : '' }}">{{ $timeLabel ?: '-' }}</time>
        </span>
        <span class="atende-conversation-preview">
            <span>{{ $item->last_message ?: 'Sem mensagem' }}</span>
            @if($item->unread_count)<b>{{ $item->unread_count }}</b>@endif
        </span>
        <span class="atende-mini-tag {{ $item->status === 'waiting' ? 'warning' : '' }}">
            {{ $item->currentDepartment?->name ?? 'Triagem' }}
        </span>
        <span class="atende-conversation-state">{{ $item->status === 'waiting' ? 'Aguardando' : \App\Models\Conversation::statusLabel($item->status) }} · {{ $item->assignedUser?->name ?? 'Sem responsável' }}</span>
    </span>
</a>
