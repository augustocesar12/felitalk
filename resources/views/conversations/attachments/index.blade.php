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
        <p>Consulte, visualize e baixe os arquivos dos departamentos dos quais você participa, respeitando a mesma hierarquia dos atendimentos.</p>
    </div>
</div>

@php
    $quotaTone = match ($storageQuota['status']) {
        'blocked' => '#b42318',
        'strong_warning' => '#dc6803',
        'warning' => '#ca8a04',
        default => '#16803c',
    };
@endphp
<div class="erpro-card" style="margin-bottom:18px;padding:18px;">
    <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap;">
        <div>
            <strong>Armazenamento</strong>
            <div style="margin-top:5px;">
                {{ $formatBytes($storageQuota['occupied_bytes']) }} de {{ $formatBytes($storageQuota['quota_bytes']) }} utilizados
                · {{ $formatBytes($storageQuota['available_bytes']) }} disponíveis
            </div>
            @if(($storageQuota['pending_deletion_bytes'] ?? 0) > 0)
                <small>{{ $formatBytes($storageQuota['pending_deletion_bytes']) }} aguardando exclusão física; esse espaço continua contabilizado.</small>
            @endif
        </div>
        <strong style="color:{{ $quotaTone }}">{{ $storageQuota['percent'] }}%</strong>
    </div>
    <div role="progressbar" aria-label="Uso de armazenamento" aria-valuenow="{{ $storageQuota['percent'] }}" aria-valuemin="0" aria-valuemax="100" style="height:8px;background:#e5e7eb;border-radius:999px;overflow:hidden;margin-top:12px;">
        <div style="height:100%;width:{{ $storageQuota['percent'] }}%;background:{{ $quotaTone }};"></div>
    </div>
    @if(! $storageQuota['enabled'])
        <small>O bloqueio por quota está desativado.</small>
    @elseif($storageQuota['status'] === 'blocked')
        <small style="color:{{ $quotaTone }}">Novos uploads estão bloqueados até que haja espaço disponível.</small>
    @elseif($storageQuota['status'] === 'strong_warning' || $storageQuota['status'] === 'warning')
        <small style="color:{{ $quotaTone }}">O armazenamento está próximo do limite.</small>
    @endif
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
    @if($totals['count'] === 0)
        <div style="padding:28px 18px;text-align:center;color:#9ca3af;">
            Nenhum anexo encontrado para os filtros informados.
        </div>
    @else
        @php
            $dataQuery = array_filter([
                'filter_search' => $filters['search'],
                'contact_name' => $filters['contact_name'],
                'contact_phone' => $filters['contact_phone'],
                'media_type' => $filters['media_type'],
                'department_id' => $filters['department_id'],
                'sender_user_id' => $filters['sender_user_id'],
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
            ], static fn ($value) => $value !== '');
        @endphp
        <table class="table-erpro js-erpro-datatable" data-datatable-mode="full" data-page-length="15"
               data-server-side="true" data-ajax-url="{{ route('conversations.attachments.data', $dataQuery) }}">
            <thead>
                <tr>
                    <th data-column="file">Arquivo</th>
                    <th data-column="client" data-orderable="false">Cliente</th>
                    <th data-column="context" data-orderable="false">Contexto</th>
                    <th data-column="movement">Movimento</th>
                    <th class="no-sort" data-column="actions" data-orderable="false">Acoes</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    @endif
</div>
</div>
@endsection
