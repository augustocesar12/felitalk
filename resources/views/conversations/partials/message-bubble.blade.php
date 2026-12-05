@php
    $canEditMessage = $canEditMessage ?? (bool) ($message->can_edit_from_panel ?? false);
    $canDeleteMessage = $canDeleteMessage ?? (bool) ($message->can_delete_from_panel ?? false);
@endphp
<div class="message-row {{ $message->direction }}" data-message-id="{{ $message->id }}" data-message-status="{{ $message->status }}" data-message-updated-at="{{ $message->updated_at?->toISOString() }}">
    <div class="message-bubble">
        @php
            $attachment = $message->attachments->first();
            $mediaCaptureStatus = $message->mediaCaptureStatus();
            $internalMediaStatus = $message->internalMediaStatus();
            $mimeType = strtolower((string) ($attachment?->mime_type ?? $message->media_mime_type ?? ''));
            $messageType = strtolower((string) ($message->message_type ?? ''));
            $displayBody = $message->displayBody();
            $replyPreview = $message->replyPreview();
            $mediaUrl = $attachment
                ? route('conversations.attachments.show', [$message->conversation_id, $attachment])
                : ($mediaCaptureStatus === null ? $message->media_url : null);
            $downloadUrl = $attachment
                ? route('conversations.attachments.show', [$message->conversation_id, $attachment]) . '?download=1'
                : $message->media_url;
            $isImage = $mediaUrl && ($messageType === 'image' || str_starts_with($mimeType, 'image/'));
            $isAudio = $mediaUrl && ($messageType === 'audio' || str_starts_with($mimeType, 'audio/'));
            $isVideo = $mediaUrl && ($messageType === 'video' || str_starts_with($mimeType, 'video/'));
            $isDocument = $mediaUrl && ! $isImage && ! $isAudio && ! $isVideo;
            $attachmentLabel = $attachment?->display_name;
            $transcription = $attachment?->transcription;
            $transcriptionStaleAfterMinutes = max(1, (int) config('services.openai.transcription_stale_after_minutes', 5));
            $transcriptionIsStale = $transcription
                && in_array($transcription->status, [
                    \App\Models\ConversationAttachmentTranscription::STATUS_PENDING,
                    \App\Models\ConversationAttachmentTranscription::STATUS_PROCESSING,
                ], true)
                && ($transcription->updated_at?->lte(now()->subMinutes($transcriptionStaleAfterMinutes)) ?? false);
            $sharedContacts = collect($message->payload['parsed_shared_contacts'] ?? [])->filter(fn ($item) => is_array($item));
            $pixCopyPaste = null;
            $pixBodyText = $displayBody;

            $eventType = $message->payload['event_type'] ?? null;

            if ($eventType === 'payment.pix_copy_paste_sent') {
                $pixCopyPaste = trim($displayBody);
                $pixBodyText = '';
            } elseif ($eventType === 'payment.pix_text_sent') {
                $matches = [];

                if (preg_match('/^(?P<intro>.*?)(?:\r?\n){1,2}Copia e cola PIX:\r?\n(?P<pix>[^\r\n]+)(?P<outro>.*)$/s', $displayBody, $matches)) {
                    $pixCopyPaste = trim((string) ($matches['pix'] ?? ''));
                    $pixSections = array_filter([
                        trim((string) ($matches['intro'] ?? '')),
                        trim((string) ($matches['outro'] ?? '')),
                    ], fn ($value) => $value !== '');
                    $pixBodyText = implode("\n\n", $pixSections);
                }
            }
        @endphp
        @if($replyPreview)
            <button
                type="button"
                class="message-reply-reference"
                @if($replyPreview['message_id']) data-scroll-to-message="{{ $replyPreview['message_id'] }}" @endif
                aria-label="Ir para a mensagem citada"
            >
                <strong>{{ $replyPreview['label'] }}</strong>
                <span>{{ $replyPreview['body'] }}</span>
            </button>
        @endif
        @if($message->department?->name)
            <div style="font-size:11px;font-weight:700;color:#6b7280;margin-bottom:4px;">
                {{ $message->department->name }}
            </div>
        @endif
        @if($pixBodyText !== '')
            <div class="message-body-text" style="white-space:pre-wrap;">{{ $pixBodyText }}</div>
        @endif
        @if($pixCopyPaste)
            <div style="margin-top:10px;padding:10px 12px;border:1px solid rgba(37,99,235,.18);border-radius:10px;background:#f8fbff;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                    <strong style="font-size:12px;color:#1e3a8a;">Copia e cola PIX</strong>
                    <button
                        type="button"
                        class="btn-outline-erpro"
                        data-copy-pix="1"
                        data-copy-text="{{ $pixCopyPaste }}"
                        style="padding:5px 9px;font-size:12px;"
                    >
                        Copiar PIX
                    </button>
                </div>
                <textarea
                    readonly
                    rows="4"
                    style="margin-top:8px;width:100%;font-size:12px;line-height:1.45;border:1px solid #bfdbfe;border-radius:8px;padding:10px;background:#fff;color:#0f172a;resize:vertical;"
                >{{ $pixCopyPaste }}</textarea>
            </div>
        @endif
        @if($message->displayEditLabel())
            <div style="margin-top:6px;font-size:11px;color:#64748b;">{{ $message->displayEditLabel() }}</div>
        @endif
        @if(! $attachment && $mediaCaptureStatus === \App\Services\WhatsApp\ConversationAttachmentService::CAPTURE_QUOTA_BLOCKED)
            <div role="status" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(180,83,9,.25);border-radius:8px;background:#fffbeb;color:#92400e;font-size:12px;">
                <i class="bi bi-hourglass-split"></i> A mídia foi recebida e aguarda espaço de armazenamento para ficar disponível.
            </div>
        @elseif(! $attachment && $mediaCaptureStatus === \App\Services\WhatsApp\ConversationAttachmentService::CAPTURE_REJECTED)
            <div role="status" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(180,83,9,.25);border-radius:8px;background:#fffbeb;color:#92400e;font-size:12px;">
                Documento inválido ou restrito. O arquivo não foi armazenado.
            </div>
        @elseif(! $attachment && in_array($mediaCaptureStatus, [
            \App\Services\WhatsApp\ConversationAttachmentService::CAPTURE_PENDING,
            \App\Services\WhatsApp\ConversationAttachmentService::CAPTURE_PROVIDER_FAILED,
            \App\Services\WhatsApp\ConversationAttachmentService::CAPTURE_STORAGE_FAILED,
        ], true))
            <div role="status" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(71,85,105,.2);border-radius:8px;background:#f8fafc;color:#475569;font-size:12px;">
                <i class="bi bi-clock-history"></i> A mídia foi recebida e ainda está sendo preparada para consulta.
            </div>
        @endif
        @if(! $attachment && $internalMediaStatus === 'quota_blocked')
            <div role="status" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(180,83,9,.25);border-radius:8px;background:#fffbeb;color:#92400e;font-size:12px;">
                <i class="bi bi-hourglass-split"></i> Arquivo aguardando espaço de armazenamento. O envio ainda não foi concluído.
            </div>
        @elseif(! $attachment && in_array($internalMediaStatus, ['pending', 'storage_failed'], true))
            <div role="status" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(71,85,105,.2);border-radius:8px;background:#f8fafc;color:#475569;font-size:12px;">
                <i class="bi bi-clock-history"></i> Arquivo em preparação. O envio ainda não foi concluído.
            </div>
        @endif
        @if($canEditMessage)
            <details class="message-edit-details">
                <summary><i class="bi bi-pencil"></i> Editar mensagem</summary>
                <form method="POST" action="{{ route('conversations.messages.update', [$message->conversation_id, $message]) }}" class="message-edit-form">
                    @csrf
                    @method('PUT')
                    <textarea name="body" rows="2" class="form-control-erpro">{{ $message->body }}</textarea>
                    <div class="message-edit-actions"><button type="submit" class="btn-primary-erpro">Salvar ajuste</button></div>
                </form>
            </details>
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
                    @if($transcription?->status === \App\Models\ConversationAttachmentTranscription::STATUS_COMPLETED)
                        <details style="margin-top:8px;padding:8px 10px;border:1px solid rgba(15,23,42,.12);border-radius:8px;background:rgba(248,250,252,.85);">
                            <summary style="cursor:pointer;font-size:12px;font-weight:700;color:#334155;">
                                <i class="bi bi-file-text"></i> Ver transcricao
                            </summary>
                            <div style="margin-top:8px;white-space:pre-wrap;font-size:13px;line-height:1.5;color:#334155;">{{ $transcription->transcript }}</div>
                            <div style="margin-top:6px;font-size:10px;color:#64748b;">Transcricao automatica; confira informacoes importantes.</div>
                        </details>
                    @elseif(in_array($transcription?->status, [
                        \App\Models\ConversationAttachmentTranscription::STATUS_PENDING,
                        \App\Models\ConversationAttachmentTranscription::STATUS_PROCESSING,
                    ], true) && ! $transcriptionIsStale)
                        <div style="margin-top:6px;font-size:11px;color:#64748b;">
                            <i class="bi bi-hourglass-split"></i> Transcrevendo audio...
                        </div>
                    @elseif($transcriptionIsStale)
                        <div style="margin-top:6px;font-size:11px;color:#92400e;">
                            <i class="bi bi-exclamation-triangle"></i> A transcricao demorou mais que o esperado.
                        </div>
                    @elseif($transcription?->status === \App\Models\ConversationAttachmentTranscription::STATUS_FAILED)
                        <div role="alert" style="margin-top:8px;padding:8px 10px;border:1px solid rgba(185,28,28,.2);border-radius:8px;background:rgba(254,242,242,.9);font-size:11px;line-height:1.45;color:#991b1b;">
                            <div style="font-weight:700;">
                                <i class="bi bi-exclamation-triangle"></i> Transcrição não concluída
                            </div>
                            <div style="margin-top:3px;">
                                {{ $transcription->error_message ?: 'Não foi possível transcrever este áudio. Tente novamente em alguns minutos.' }}
                            </div>
                        </div>
                    @endif
                    @if(
                        $attachment?->direction === 'inbound'
                        && auth()->check()
                        && ! auth()->user()->isViewer()
                        && auth()->user()->hasFeature('audio_transcription')
                        && (bool) config('services.openai.transcription_enabled', false)
                        && filled(config('services.openai.api_key'))
                        && (! $transcription || $transcriptionIsStale || in_array($transcription->status, [
                            \App\Models\ConversationAttachmentTranscription::STATUS_FAILED,
                            \App\Models\ConversationAttachmentTranscription::STATUS_SKIPPED,
                        ], true))
                    )
                        <form method="POST" action="{{ route('conversations.attachments.transcription.store', [$message->conversation_id, $attachment]) }}" style="margin-top:8px;">
                            @csrf
                            <button type="submit" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">
                                <i class="bi bi-soundwave"></i>
                                {{ $transcription ? 'Tentar transcrever novamente' : 'Transcrever audio' }}
                            </button>
                        </form>
                    @endif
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
        @if(($canReply ?? false) && (filled($message->external_message_id) || blank($message->whatsapp_instance_id)) && ! $message->isDeletedFromPanel())
            <button
                type="button"
                class="message-quote-reply"
                data-reply-message-id="{{ $message->id }}"
                data-reply-label="{{ $message->direction === 'inbound' ? 'Cliente' : ($message->senderUser?->name ?: 'Atendente') }}"
                data-reply-preview="{{ \Illuminate\Support\Str::limit($displayBody, 180) }}"
            ><i class="bi bi-reply"></i> Responder</button>
        @endif
        @if(($canFollow ?? false) && ! $message->isDeletedFromPanel())
            <button
                type="button"
                class="message-follow-action {{ (int) ($conversationFollow?->conversation_message_id ?? 0) === (int) $message->id ? 'is-active' : '' }}"
                data-follow-message-id="{{ $message->id }}"
                title="Acompanhar esta mensagem"
            ><i class="bi bi-star"></i> Acompanhar</button>
        @endif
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
        @if($message->direction === 'outbound' && $message->status === 'failed' && ! $message->isDeletedFromPanel() && ($messageType === 'text' || $attachment))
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
