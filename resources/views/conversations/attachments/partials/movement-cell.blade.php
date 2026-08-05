<div class="attachment-stack-cell">
    <div>
        <span class="attachment-direction-badge {{ $attachment->direction === 'outbound' ? 'outbound' : 'inbound' }}">
            {{ $attachment->direction === 'outbound' ? 'Saida' : 'Entrada' }}
        </span>
    </div>
    <div class="attachment-meta-text" style="margin-top:8px;">{{ $attachment->created_at?->format('d/m/Y H:i') }}</div>
</div>
