<div class="attachment-file-cell">
    <strong>{{ $attachment->display_name }}</strong>
    <div class="attachment-meta-text">{{ $attachment->mime_type }}</div>
    @if($attachment->original_name && $attachment->original_name !== $attachment->display_name)
        <div class="attachment-meta-text muted">Original: {{ $attachment->original_name }}</div>
    @endif
    <div class="attachment-inline-group">
        <span class="attachment-type-badge {{ $attachment->media_type }}">
            {{ \App\Models\ConversationMessage::typeLabel($attachment->media_type) }}
        </span>
        <span class="attachment-meta-text">{{ $formattedSize }}</span>
    </div>
</div>
