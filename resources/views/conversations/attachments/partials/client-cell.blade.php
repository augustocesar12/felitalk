<div class="attachment-contact-cell">
    <strong>{{ $attachment->conversation?->contact?->name ?: 'Sem nome' }}</strong>
    <div class="attachment-meta-text">{{ $attachment->conversation?->contact?->phone ?: '-' }}</div>
</div>
