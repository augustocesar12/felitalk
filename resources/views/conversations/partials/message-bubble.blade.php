@php
    $canEditMessage = $canEditMessage ?? (bool) ($message->can_edit_from_panel ?? false);
    $canDeleteMessage = $canDeleteMessage ?? (bool) ($message->can_delete_from_panel ?? false);
@endphp
<div class="message-row {{ $message->direction }}" data-message-id="{{ $message->id }}" data-message-status="{{ $message->status }}" data-message-updated-at="{{ $message->updated_at?->toISOString() }}">
    <div class="message-bubble">
        @php
            $attachment = $message->attachments->first();
            $mimeType = strtolower((string) ($attachment?->mime_type ?? $message->media_mime_type ?? ''));
            $messageType = strtolower((string) ($message->message_type ?? ''));
            $mediaUrl = $attachment
                ? route('conversations.attachments.show', [$message->conversation_id, $attachment])
                : $message->media_url;
            $downloadUrl = $attachment
                ? route('conversations.attachments.show', [$message->conversation_id, $attachment]) . '?download=1'
                : $message->media_url;
            $isImage = $mediaUrl && ($messageType === 'image' || str_starts_with($mimeType, 'image/'));
            $isAudio = $mediaUrl && ($messageType === 'audio' || str_starts_with($mimeType, 'audio/'));
            $isVideo = $mediaUrl && ($messageType === 'video' || str_starts_with($mimeType, 'video/'));
            $isDocument = $mediaUrl && ! $isImage && ! $isAudio && ! $isVideo;
            $attachmentLabel = $attachment?->display_name;
            $sharedContacts = collect($message->payload['parsed_shared_contacts'] ?? [])->filter(fn ($item) => is_array($item));
        @endphp
        @if($message->department?->name)
            <div style="font-size:11px;font-weight:700;color:#6b7280;margin-bottom:4px;">
                {{ $message->department->name }}
            </div>
        @endif
        <div class="message-body-text" style="white-space:pre-wrap;">{{ $message->displayBody() }}</div>
        @if($message->displayEditLabel())
            <div style="margin-top:6px;font-size:11px;color:#64748b;">{{ $message->displayEditLabel() }}</div>
        @endif
        @if($canEditMessage)
            <form method="POST" action="{{ route('conversations.messages.update', [$message->conversation_id, $message]) }}" class="message-edit-form" style="margin-top:10px;">
                @csrf
                @method('PUT')
                <textarea name="body" rows="3" class="form-control-erpro" style="font-size:13px;">{{ $message->body }}</textarea>
                <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:8px;flex-wrap:wrap;">
                    <button type="submit" class="btn-primary-erpro" style="padding:5px 9px;font-size:12px;">
                        Salvar ajuste
                    </button>
                </div>
            </form>
        @endif
        @if($messageType === 'contact' && $sharedContacts->isNotEmpty())
            <div style="margin-top:10px;padding:10px 12px;border:1px solid rgba(37,99,235,.18);border-radius:10px;background:#f8fbff;">
                @foreach($sharedContacts as $sharedContact)
                    <div style="font-size:13px;font-weight:700;color:#1e3a8a;">{{ $sharedContact['name'] ?? 'Contato compartilhado' }}</div>
                    @if(filled($sharedContact['phone'] ?? null))
                        <div style="font-size:12px;color:#475569;margin-top:2px;">{{ $sharedContact['phone'] }}</div>
                    @endif
                    @if($message->conversation && auth()->check() && filled($sharedContact['phone'] ?? null))
                        <form method="POST" action="{{ route('conversations.messages.shared-contact.store', [$message->conversation_id, $message]) }}" style="margin-top:8px;">
                            @csrf
                            <input type="hidden" name="shared_contact_index" value="{{ $loop->index }}">
                            <button type="submit" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">
                                <i class="bi bi-person-plus"></i> Criar contato
                            </button>
                        </form>
                    @endif
                    @if(! $loop->last)
                        <div style="height:1px;background:#dbeafe;margin:8px 0;"></div>
                    @endif
                @endforeach
            </div>
        @endif
        @if($mediaUrl)
            <div style="margin-top:10px;">
                @if($isImage)
                    <a href="{{ $mediaUrl }}" target="_blank" rel="noopener noreferrer" style="display:block;">
                        <img src="{{ $mediaUrl }}" alt="Imagem enviada" style="max-width:100%;max-height:280px;border-radius:10px;border:1px solid rgba(0,0,0,.08);object-fit:cover;">
                    </a>
                @elseif($isAudio)
                    <audio controls preload="none" style="width:100%;">
                        <source src="{{ $mediaUrl }}" @if($mimeType) type="{{ $mimeType }}" @endif>
                        Seu navegador nao suporta reproducao de audio.
                    </audio>
                @elseif($isVideo)
                    <video controls preload="metadata" style="width:100%;max-height:280px;border-radius:10px;border:1px solid rgba(0,0,0,.08);background:#000;">
                        <source src="{{ $mediaUrl }}" @if($mimeType) type="{{ $mimeType }}" @endif>
                        Seu navegador nao suporta reproducao de video.
                    </video>
                @elseif($isDocument)
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                        <a href="{{ $mediaUrl }}" target="_blank" rel="noopener noreferrer" class="btn-outline-erpro" style="margin-top:2px;">
                            <i class="bi bi-paperclip"></i> Abrir anexo {{ $attachmentLabel ? '- ' . $attachmentLabel : '' }}
                        </a>
                        <a href="{{ $downloadUrl }}" class="btn-outline-erpro" style="margin-top:2px;">
                            <i class="bi bi-download"></i> Baixar
                        </a>
                    </div>
                @endif
            </div>
        @endif
        <div class="message-meta">
            <span>{{ ($message->received_at ?? $message->sent_at ?? $message->created_at)?->format('d/m/Y H:i') }}</span>
            @if($message->direction === 'outbound')
                <span>{{ $message->displayStatusLabel() }}</span>
            @endif
        </div>
        @if($canEditMessage || $canDeleteMessage)
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
                @if($canDeleteMessage)
                    <form method="POST" action="{{ route('conversations.messages.destroy', [$message->conversation_id, $message]) }}" class="message-delete-form">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">
                            <i class="bi bi-trash"></i> Remover
                        </button>
                    </form>
                @endif
            </div>
        @endif
        @if($message->direction === 'outbound' && $message->status === 'failed' && ! $message->isDeletedFromPanel())
            <form method="POST" action="{{ route('conversations.messages.retry', [$message->conversation_id, $message]) }}" class="message-retry-form" style="margin-top:8px;">
                @csrf
                <button type="submit" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">
                    <i class="bi bi-arrow-clockwise"></i> Reenviar
                </button>
            </form>
            <details style="margin-top:8px;font-size:12px;">
                <summary style="cursor:pointer;color:#991b1b;font-weight:600;">Ver erro raw do envio</summary>
                <pre style="margin:8px 0 0;white-space:pre-wrap;word-break:break-word;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;padding:10px;color:#7f1d1d;max-height:220px;overflow:auto;">{{ json_encode($message->payload['send_error'] ?? $message->payload ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
            </details>
        @endif
    </div>
</div>
