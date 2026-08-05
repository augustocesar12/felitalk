<div class="attachment-actions">
    <a href="{{ route('conversations.attachments.show', [$attachment->conversation_id, $attachment]) }}" class="btn-outline-erpro" target="_blank" rel="noopener noreferrer" title="Abrir anexo">
        <i class="bi bi-eye"></i>
    </a>
    <a href="{{ route('conversations.attachments.show', [$attachment->conversation_id, $attachment]) }}?download=1" class="btn-outline-erpro" title="Baixar anexo">
        <i class="bi bi-download"></i>
    </a>
    <a href="{{ route('conversations.show', $attachment->conversation_id) }}" class="btn-outline-erpro" title="Ir para a conversa">
        <i class="bi bi-chat-left-text"></i>
    </a>
</div>
