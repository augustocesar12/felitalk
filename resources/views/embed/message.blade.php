<div class="message-row {{ $message->direction }}" data-message-id="{{ $message->id }}" data-message-status="{{ $message->status }}" data-message-updated-at="{{ $message->updated_at?->toISOString() }}">
    <div class="message-bubble">
        @php($replyPreview = $message->replyPreview())
        @if($replyPreview)
            <button type="button" class="message-reply-reference" @if($replyPreview['message_id']) data-scroll-to-message="{{ $replyPreview['message_id'] }}" @endif aria-label="Ir para a mensagem citada">
                <strong>{{ $replyPreview['label'] }}</strong><span>{{ $replyPreview['body'] }}</span>
            </button>
        @endif
        @if($message->senderUser?->name)<div class="embed-message-author">{{ $message->senderUser->name }}</div>@endif
        <div class="message-body-text" style="white-space:pre-wrap">{{ $message->displayBody() }}</div>
        @foreach($message->attachments as $attachment)
            @php($url = \App\Support\ConversationRoutes::url('conversations.attachments.show', [$message->conversation_id, $attachment]))
            @if(str_starts_with($attachment->mime_type ?? '', 'image/'))
                <img class="embed-image" src="{{ $url }}" alt="{{ $attachment->display_name }}" loading="lazy">
            @elseif(str_starts_with($attachment->mime_type ?? '', 'audio/'))
                <audio controls preload="none" src="{{ $url }}"></audio>
            @endif
            <a class="embed-file" href="{{ $url }}?download=1" download><i class="bi bi-paperclip"></i> {{ $attachment->display_name ?: 'Baixar anexo' }}</a>
        @endforeach
        <div class="message-meta"><span>{{ $message->created_at?->format('d/m H:i') }}</span><span>{{ $message->direction === 'inbound' ? 'Recebida' : $message->displayStatusLabel() }}</span></div>
        @if(($canReply ?? false) && (filled($message->external_message_id) || blank($message->whatsapp_instance_id)) && ! $message->isDeletedFromPanel())
            <button type="button" class="message-quote-reply" data-reply-message-id="{{ $message->id }}" data-reply-label="{{ $message->direction === 'inbound' ? 'Cliente' : ($message->senderUser?->name ?: 'Atendente') }}" data-reply-preview="{{ \Illuminate\Support\Str::limit($message->displayBody(), 180) }}"><i class="bi bi-reply"></i> Responder</button>
        @endif
        @if($message->status === 'failed' && $message->direction === 'outbound' && in_array('reply', request()->attributes->get('embed_grant')->identity->application->permissions ?? [], true))
            <form class="message-retry-form" method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.messages.retry', [$message->conversation_id, $message]) }}">
                @csrf<button class="btn-outline-erpro" type="submit">Tentar novamente</button>
            </form>
        @endif
    </div>
</div>
