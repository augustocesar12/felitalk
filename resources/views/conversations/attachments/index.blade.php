@extends('layouts.painel')
@section('title', 'Anexos')

@php
    $formatBytes = static function (int $bytes): string {
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / 1024 / 1024 / 1024, 1, ',', '.') . ' GB';
        }

        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / 1024 / 1024, 1, ',', '.') . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        }

        return $bytes . ' B';
    };
@endphp

@section('content')
<div class="attachments-page">
<div class="page-header">
    <div>
        <h1>Anexos</h1>
        <p>Gerencie os arquivos enviados e recebidos no WhatsApp com a mesma regra de visibilidade dos atendimentos.</p>
    </div>
</div>

<div class="stats-grid" style="margin-bottom:18px;">
    <div class="stat-card compact">
        <span class="stat-label">Total de anexos</span>
        <strong class="stat-value">{{ $totals['count'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Espaco ocupado</span>
        <strong class="stat-value">{{ $formatBytes($totals['size']) }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Imagens</span>
        <strong class="stat-value">{{ $totals['images'] }}</strong>
    </div>
    <div class="stat-card compact">
        <span class="stat-label">Documentos</span>
        <strong class="stat-value">{{ $totals['documents'] }}</strong>
    </div>
</div>

<div class="erpro-card filters-card-erpro" style="margin-bottom:18px;">
    <form method="GET" action="{{ route('conversations.attachments.index') }}">
        <div class="filters-grid-erpro">
            <div>
                <label class="form-label-erpro">Buscar</label>
                <input type="text" name="search" value="{{ $filters['search'] }}" class="form-control-erpro" placeholder="Arquivo, atendente, tipo ou qualquer coluna da lista">
            </div>
            <div>
                <label class="form-label-erpro">Nome do contato</label>
                <input type="text" name="contact_name" value="{{ $filters['contact_name'] }}" class="form-control-erpro" placeholder="Ex.: Maria Silva">
            </div>
            <div>
                <label class="form-label-erpro">Telefone do contato</label>
                <input type="text" name="contact_phone" value="{{ $filters['contact_phone'] }}" class="form-control-erpro" placeholder="Ex.: 5517999999999">
            </div>
            <div>
                <label class="form-label-erpro">Tipo</label>
                <select name="media_type" class="form-select-erpro">
                    <option value="">Todos</option>
                    <option value="image" @selected($filters['media_type'] === 'image')>Imagem</option>
                    <option value="document" @selected($filters['media_type'] === 'document')>Documento</option>
                    <option value="audio" @selected($filters['media_type'] === 'audio')>Audio</option>
                    <option value="video" @selected($filters['media_type'] === 'video')>Video</option>
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Departamento</label>
                <select name="department_id" class="form-select-erpro">
                    <option value="">Todos</option>
                    @foreach($departments as $department)
                        <option value="{{ $department->id }}" @selected($filters['department_id'] === (string) $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label-erpro">Atendente</label>
                <select name="sender_user_id" class="form-select-erpro">
                    <option value="">Todos</option>
                    @foreach($senders as $sender)
                        <option value="{{ $sender->id }}" @selected($filters['sender_user_id'] === (string) $sender->id)>{{ $sender->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label-erpro">De</label>
                <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="form-control-erpro">
            </div>
            <div>
                <label class="form-label-erpro">Ate</label>
                <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="form-control-erpro">
            </div>
        </div>
        <div class="filters-actions-erpro">
            <a href="{{ route('conversations.attachments.index') }}" class="btn-outline-erpro">
                <i class="bi bi-arrow-counterclockwise"></i> Limpar
            </a>
            <button type="submit" class="btn-primary-erpro">
                <i class="bi bi-funnel"></i> Filtrar
            </button>
        </div>
    </form>
</div>

<div class="erpro-card table-responsive-erpro attachments-table-card">
    @if($attachments->isEmpty())
        <div style="padding:28px 18px;text-align:center;color:#9ca3af;">
            Nenhum anexo encontrado para os filtros informados.
        </div>
    @else
        <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="15">
            <thead>
                <tr>
                    <th>Arquivo</th>
                    <th>Cliente</th>
                    <th>Contexto</th>
                    <th>Movimento</th>
                    <th class="no-sort">Acoes</th>
                </tr>
            </thead>
            <tbody>
                @foreach($attachments as $attachment)
                    <tr>
                        <td class="attachment-file-cell">
                            <strong>{{ $attachment->display_name }}</strong>
                            <div class="attachment-meta-text">{{ $attachment->mime_type }}</div>
                            @if($attachment->original_name && $attachment->original_name !== $attachment->display_name)
                                <div class="attachment-meta-text muted">Original: {{ $attachment->original_name }}</div>
                            @endif
                            <div class="attachment-inline-group">
                                <span class="attachment-type-badge {{ $attachment->media_type }}">
                                    {{ \App\Models\ConversationMessage::typeLabel($attachment->media_type) }}
                                </span>
                                <span class="attachment-meta-text">{{ $formatBytes((int) $attachment->file_size) }}</span>
                            </div>
                        </td>
                        <td class="attachment-contact-cell">
                            <strong>{{ $attachment->conversation?->contact?->name ?: 'Sem nome' }}</strong>
                            <div class="attachment-meta-text">{{ $attachment->conversation?->contact?->phone ?: '-' }}</div>
                        </td>
                        <td>
                            <div class="attachment-stack-cell">
                                <strong>{{ $attachment->department?->name ?: '-' }}</strong>
                                <div class="attachment-meta-text">{{ $attachment->message?->senderUser?->name ?: 'Sistema / cliente' }}</div>
                            </div>
                        </td>
                        <td>
                            <div class="attachment-stack-cell">
                                <div>
                                    <span class="attachment-direction-badge {{ $attachment->direction === 'outbound' ? 'outbound' : 'inbound' }}">
                                        {{ $attachment->direction === 'outbound' ? 'Saida' : 'Entrada' }}
                                    </span>
                                </div>
                                <div class="attachment-meta-text" style="margin-top:8px;">{{ $attachment->created_at?->format('d/m/Y H:i') }}</div>
                            </div>
                        </td>
                        <td>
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
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
</div>
@endsection
