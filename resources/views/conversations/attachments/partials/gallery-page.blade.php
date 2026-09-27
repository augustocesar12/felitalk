<div class="row g-3">
    @forelse($attachments as $attachment)
        @php
            $url = route('conversations.attachments.show', [$attachment->conversation_id, $attachment]);
            $mime = strtolower(trim(explode(';', $attachment->mime_type, 2)[0]));
        @endphp
        <div class="col-12 col-md-6 col-lg-4">
            <article class="border rounded p-3 h-100 attachment-gallery-card">
                <strong class="d-block text-break">{{ $attachment->display_name }}</strong>
                <p class="small text-muted mb-2 text-break">
                    {{ $attachment->mime_type }} · {{ number_format($attachment->file_size / 1024, 1, ',', '.') }} KB<br>
                    {{ $attachment->direction === 'inbound' ? 'Recebido' : 'Enviado' }} · {{ $attachment->created_at?->format('d/m/Y H:i') }}<br>
                    {{ $attachment->message?->senderUser?->name ?: ($attachment->direction === 'inbound' ? 'Contato' : 'Sistema') }} · Mensagem #{{ $attachment->conversation_message_id }}
                </p>
                @if($attachment->media_type === 'image')
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer"><img src="{{ $url }}" alt="{{ $attachment->display_name }}" class="w-100 rounded mb-2" style="max-height:180px;object-fit:contain;" loading="lazy"></a>
                @elseif($attachment->media_type === 'audio')
                    <audio controls preload="none" class="w-100 mb-2" src="{{ $url }}"></audio>
                @elseif($attachment->media_type === 'video')
                    <video controls preload="none" class="w-100 mb-2" style="max-height:180px;" src="{{ $url }}"></video>
                @endif
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn-outline-erpro" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $mime === 'application/pdf' ? 'Abrir PDF' : 'Abrir' }}</a>
                    <a class="btn-outline-erpro" href="{{ $url }}?download=1">Baixar</a>
                    <a class="btn-outline-erpro" href="{{ route('conversations.show', $attachment->conversation_id) }}?message_id={{ $attachment->conversation_message_id }}">Localizar mensagem</a>
                </div>
                @if($showTranscriptions && $attachment->transcription?->status === 'completed')
                    <details class="mt-3">
                        <summary>Transcrição disponível</summary>
                        <div class="mt-2 text-break" style="white-space:pre-wrap;">{{ $attachment->transcription->transcript }}</div>
                    </details>
                @endif
                @if($showOcr && $attachment->ocrResult?->status === 'completed')
                    <details class="mt-3">
                        <summary>OCR disponível</summary>
                        <div class="mt-2 text-break" style="white-space:pre-wrap;">{{ $attachment->ocrResult->raw_text }}</div>
                    </details>
                @endif
            </article>
        </div>
    @empty
        <p class="text-muted">Nenhum anexo encontrado para este filtro.</p>
    @endforelse
</div>
@if($attachments->hasPages())
    <nav class="d-flex justify-content-between align-items-center mt-3" aria-label="Páginas de anexos">
        <button type="button" class="btn-outline-erpro" data-attachment-page="{{ max(1, $attachments->currentPage() - 1) }}" @disabled($attachments->onFirstPage())>Anterior</button>
        <span>Página {{ $attachments->currentPage() }} de {{ $attachments->lastPage() }}</span>
        <button type="button" class="btn-outline-erpro" data-attachment-page="{{ $attachments->currentPage() + 1 }}" @disabled(! $attachments->hasMorePages())>Próxima</button>
    </nav>
@endif
