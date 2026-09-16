@extends('layouts.painel')
@section('title', 'Dashboard')
@section('content')
<div class="container-erpro">
    <h1>Visão do atendimento</h1>
    <p>Resumo da sua organização.</p>
    <div class="row g-3 mb-4">
        @foreach([
            ['Atendimentos', $stats->total, 'all'],
            ['Aguardando', $stats->waiting, 'waiting'],
            ['Em atendimento', $stats->open_count, 'open'],
            ['Sem responsável', $stats->unassigned, 'unassigned'],
            ['Mensagens não lidas', $stats->unread, 'unread'],
            ['Encerrados', $stats->closed_count, 'closed'],
        ] as [$label, $value, $filter])
            <div class="col-6 col-lg-4">
                <a class="card-erpro p-3 d-block h-100" href="{{ route('conversations.index', ['filter' => $filter]) }}">
                    <span>{{ $label }}</span><strong class="d-block fs-2">{{ $value ?? 0 }}</strong>
                </a>
            </div>
        @endforeach
    </div>
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-4"><div class="card-erpro p-3 h-100"><span>Novos atendimentos hoje</span><strong class="d-block fs-2">{{ $newToday }}</strong></div></div>
        <div class="col-6 col-lg-4"><div class="card-erpro p-3 h-100"><span>Mensagens hoje</span><strong class="d-block fs-2">{{ $messagesToday }}</strong></div></div>
        <div class="col-6 col-lg-4"><div class="card-erpro p-3 h-100"><span>Canais conectados</span><strong class="d-block fs-2">{{ $activeChannels }}</strong></div></div>
    </div>
    <div class="card-erpro p-3">
        <h2 class="h5">Atendimentos recentes</h2>
        @forelse($recentConversations as $conversation)
            <a class="d-flex justify-content-between border-top py-2" href="{{ route('conversations.show', $conversation) }}">
                <span>#{{ $conversation->id }} · {{ $conversation->contact?->name ?? 'Contato' }}</span>
                <span>{{ \App\Models\Conversation::statusLabel($conversation->status) }} · {{ $conversation->last_message_at?->format('d/m H:i') ?? 'Sem mensagem' }}</span>
            </a>
        @empty
            <p class="mb-0">Nenhum atendimento registrado.</p>
        @endforelse
    </div>
</div>
@endsection
