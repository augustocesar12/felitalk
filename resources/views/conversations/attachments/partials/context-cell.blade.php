<div class="attachment-stack-cell">
    <strong>{{ $attachment->department?->name ?: '-' }}</strong>
    <div class="attachment-meta-text">{{ $attachment->message?->senderUser?->name ?: 'Sistema / cliente' }}</div>
</div>
