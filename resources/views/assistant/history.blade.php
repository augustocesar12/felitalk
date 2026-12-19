@extends('layouts.painel')
@section('title', 'Histórico do assistente')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h4 mb-0">Histórico do assistente</h1>
        <a class="btn btn-outline-primary" href="{{ route('assistant.index') }}">Voltar aos registros</a>
    </div>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Importar exportação do WhatsApp</h2>
        <p class="text-muted">Selecione o grupo autorizado e envie o TXT ou ZIP exportado com as mídias. O histórico não dispara mensagens nem confirma pagamentos. A análise em lote processa até 200 mensagens em ordem cronológica. Pedidos explícitos podem ser registrados automaticamente. Casos ambíguos permanecem para revisão.</p>
        <form method="post" action="{{ route('assistant.history.import') }}" enctype="multipart/form-data" class="row g-3">
            @csrf
            <div class="col-md-5"><label for="group" class="form-label">Grupo de origem</label>
                <select id="group" name="group" class="form-select" required><option value="">Selecione</option>
                @foreach($groups as $group)<option value="{{ $group->chat_jid }}">{{ $group->chat_jid }}</option>@endforeach</select></div>
            <div class="col-md-7"><label for="archive" class="form-label">Arquivo (TXT 5 MB / ZIP 50 MB)</label>
                <input id="archive" name="archive" type="file" accept=".txt,.zip" required class="form-control"></div>
            <div class="col-12"><div class="form-check">
                <input id="confirm_group" name="confirm_group" type="checkbox" value="1" required class="form-check-input">
                <label for="confirm_group" class="form-check-label">Confirmo que o arquivo pertence a este grupo e que posso importar seu conteúdo.</label>
            </div></div>
            <div class="col-12"><button class="btn btn-primary" @disabled($groups->isEmpty())>Importar histórico</button></div>
        </form>
    </div></div>
    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Importações recentes</h2>
        @forelse($imports as $import)
            @php($counts = json_decode($import->result ?? '{}', true))
            <div class="border-bottom py-2">
                <strong>#{{ $import->id }} · {{ ['queued'=>'Na fila','processing'=>'Processando','completed'=>'Concluída','partial'=>'Parcial','failed'=>'Falhou'][$import->state] ?? $import->state }}</strong>
                <span class="text-muted small">{{ $import->created_at }} · {{ $import->chat_jid }}</span>
                @if($counts)<div class="small">Novas: {{ $counts['imported'] ?? 0 }} · Duplicadas: {{ $counts['duplicates'] ?? 0 }} · Período já atendido: {{ $counts['overlap'] ?? 0 }} · Mídias salvas: {{ $counts['media'] ?? 0 }} · Mídias faltantes: {{ $counts['media_missing'] ?? 0 }} · Arquivos sem vínculo: {{ $counts['unlinked_files'] ?? 0 }}</div>@endif
                @if(in_array($import->state,['partial','failed']))<div class="small text-muted">Confira o formato, limites, scanner e mídias; é possível reenviar o arquivo sem duplicar mensagens iguais.</div>@endif
            </div>
        @empty<p class="text-muted">Nenhuma importação.</p>@endforelse
        <a href="{{ route('assistant.history') }}" class="btn btn-sm btn-outline-secondary mt-2">Atualizar situação</a>
    </div></div>
    <div class="card"><div class="card-body">
        <h2 class="h6">Mensagens históricas</h2>
        @if($configuration->enabled && config('assistant.processing_enabled') && $groups->isNotEmpty())
            <form method="post" action="{{ route('assistant.history.analyze-batch') }}" class="row g-2 align-items-end mb-3">
                @csrf
                <div class="col-md-6"><label for="batch_group" class="form-label">Grupo para análise</label>
                    <select class="form-select" id="batch_group" name="group" required>
                        @foreach($groups as $group)<option value="{{ $group->chat_jid }}">{{ $group->chat_jid }}</option>@endforeach
                    </select>
                </div>
                <div class="col-auto"><button class="btn btn-outline-primary">Analisar histórico (até 200)</button></div>
            </form>
        @endif
        @forelse($messages as $message)
            <div class="border-bottom py-3">
                <div class="d-flex flex-wrap justify-content-between gap-2"><strong>{{ $message->historical_sender ?? 'Aviso do grupo' }}</strong><span class="small text-muted">{{ $message->historical_at?->format('d/m/Y H:i:s') }} · #{{ $message->id }}</span></div>
                <div class="text-break" style="white-space: pre-wrap">{{ $message->body }}</div>
                @if($attachments->has($message->id))<a class="btn btn-sm btn-outline-secondary mt-2" href="{{ route('assistant.history.attachment', $message->id) }}">Baixar evidência</a>@endif
                @if($message->error_code === 'history_media_missing')<p class="text-danger small mb-0">Mídia ausente ou não aceita.</p>@elseif($message->error_code)<p class="text-warning small mb-0">Análise não concluída; tente novamente.</p>@endif
                @if($message->state === 'historical' && $message->historical_sender && $message->error_code !== 'history_media_missing' && $configuration->enabled && config('assistant.processing_enabled'))
                    <form method="post" action="{{ route('assistant.history.analyze', $message->id) }}" class="mt-2">@csrf<button class="btn btn-sm btn-primary">Analisar para revisão</button></form>
                @elseif(in_array($message->state, ['history_analyzed','history_reanalyzed','history_v2_analyzed']))<span class="badge bg-success mt-2">Analisada</span>
                @elseif(in_array($message->state, ['history_queued','history_requeued','history_processing']))<span class="badge bg-info mt-2">Análise em andamento</span>@endif
            </div>
        @empty<p class="text-muted mb-0">Nenhuma mensagem importada.</p>@endforelse
        {{ $messages->links() }}
    </div></div>
</div>
@endsection


