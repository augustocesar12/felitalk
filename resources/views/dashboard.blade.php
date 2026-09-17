@extends('layouts.painel')
@section('title', 'Dashboard')
@section('content')
<div class="container-erpro">
    <header class="ft-dashboard-header"><div><h1>Dashboard</h1><p>Visão imediata da operação de atendimento.</p></div><a class="btn-primary-erpro" href="{{ route('conversations.index') }}">Abrir atendimentos</a></header>
    <h2 class="ft-dashboard-title">Fila atual</h2>
    <div class="ft-dashboard-grid">
        @foreach([
            ['Sem responsável', $stats->unassigned, 'unassigned'],
            ['Aguardando', $stats->waiting, 'waiting'],
            ['Em atendimento', $stats->open_count, 'open'],
            ['Mensagens não lidas', $stats->unread, 'unread'],
        ] as [$label, $value, $filter])
            <a class="ft-dashboard-card {{ in_array($filter, ['unassigned', 'waiting'], true) && $value > 0 ? 'is-attention' : '' }}" href="{{ route('conversations.index', ['filter' => $filter]) }}">
                <span>{{ $label }}</span><strong>{{ $value ?? 0 }}</strong><small>Ver atendimentos <i class="bi bi-arrow-right"></i></small>
            </a>
        @endforeach
    </div>
    <h2 class="ft-dashboard-title">Volume do dia e saúde da operação</h2>
    <div class="ft-dashboard-grid">
        <div class="ft-dashboard-card"><span>Novos atendimentos hoje</span><strong>{{ $newToday }}</strong></div>
        <div class="ft-dashboard-card"><span>Mensagens hoje</span><strong>{{ $messagesToday }}</strong></div>
        <div class="ft-dashboard-card"><span>Canais conectados</span><strong>{{ $activeChannels }}</strong></div>
        <a class="ft-dashboard-card" href="{{ route('conversations.index', ['filter' => 'closed']) }}"><span>Encerrados</span><strong>{{ $stats->closed_count }}</strong><small>Ver atendimentos</small></a>
    </div>
    <div class="card-erpro p-3">
        <h2 class="h5">Atendimentos recentes</h2>
        @forelse($recentConversations as $conversation)
            <a class="d-flex justify-content-between border-top py-2" href="{{ route('conversations.show', $conversation) }}">
                <span>#{{ $conversation->id }} · {{ $conversation->contact?->name ?? 'Contato' }}</span>
                <span>{{ \App\Models\Conversation::statusLabel($conversation->status) }} · {{ $conversation->last_message_at?->format('d/m H:i') ?? 'Sem mensagem' }}</span>
            </a>
        @empty
            <div class="ft-empty-state"><i class="bi bi-chat-dots" aria-hidden="true"></i><strong>Nenhum atendimento registrado</strong><p>As conversas recentes aparecerão aqui quando a operação começar.</p></div>
        @endforelse
    </div>
</div>
@endsection
