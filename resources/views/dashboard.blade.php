@extends('layouts.painel')
@section('title', 'Dashboard')
@section('content')
<div class="container-erpro ft-admin-dashboard">
    <header class="ft-dashboard-hero">
        <div>
            <span class="ft-dashboard-eyebrow"><i class="bi bi-shield-check" aria-hidden="true"></i> Visão administrativa</span>
            <h1>Dashboard</h1>
            <p>Acompanhe a fila, a atividade e os canais da sua organização em um só lugar.</p>
            <span class="ft-dashboard-updated">Dados até {{ now()->format('d/m/Y H:i') }}</span>
        </div>
        <a class="btn-primary-erpro" href="{{ route('conversations.index') }}"><i class="bi bi-chat-dots" aria-hidden="true"></i> Abrir atendimentos</a>
    </header>

    <div class="ft-dashboard-section-heading"><div><span>AGORA</span><h2>Fila de atendimento</h2></div><p>Priorize as conversas que precisam de ação.</p></div>
    <div class="ft-dashboard-grid">
        @foreach([
            ['Sem responsável', (int) $stats->unassigned, 'unassigned', 'bi-person-exclamation', 'Conversas sem atendente'],
            ['Aguardando', (int) $stats->waiting, 'waiting', 'bi-hourglass-split', 'Aguardando atendimento'],
            ['Em atendimento', (int) $stats->open_count, 'open', 'bi-headset', 'Conversas abertas'],
            ['Mensagens não lidas', (int) $stats->unread, 'unread', 'bi-envelope-exclamation', 'Total de mensagens pendentes'],
        ] as [$label, $value, $filter, $icon, $description])
            <a class="ft-dashboard-card {{ in_array($filter, ['unassigned', 'waiting'], true) && $value > 0 ? 'is-attention' : '' }}" href="{{ route('conversations.index', ['filter' => $filter]) }}">
                <span class="ft-dashboard-card-top"><span>{{ $label }}</span><i class="bi {{ $icon }}" aria-hidden="true"></i></span>
                <strong>{{ number_format($value, 0, ',', '.') }}</strong>
                <small>{{ $description }} <i class="bi bi-arrow-up-right" aria-hidden="true"></i></small>
            </a>
        @endforeach
    </div>

    <div class="ft-dashboard-section-heading"><div><span>HOJE</span><h2>Movimento da operação</h2></div><p>Indicadores do dia e tendência dos últimos sete dias.</p></div>
    <div class="ft-dashboard-overview">
        <section class="ft-dashboard-panel ft-dashboard-trend" aria-labelledby="volume-title">
            <div class="ft-dashboard-panel-heading"><div><h3 id="volume-title">Novos atendimentos</h3><p>Volume diário · últimos 7 dias</p></div><span class="ft-dashboard-panel-icon"><i class="bi bi-bar-chart" aria-hidden="true"></i></span></div>
            <div class="ft-dashboard-trend-total"><strong>{{ number_format($newToday, 0, ',', '.') }}</strong><span>abertos hoje</span></div>
            <div class="ft-dashboard-bars" role="img" aria-label="Novos atendimentos nos últimos sete dias: {{ $dailyVolume->map(fn ($day) => $day['date'].' — '.$day['count'])->implode('; ') }}">
                @foreach($dailyVolume as $day)
                    <div class="ft-dashboard-bar-column" title="{{ $day['date'] }}: {{ $day['count'] }} atendimentos">
                        <span class="ft-dashboard-bar-value">{{ $day['count'] }}</span>
                        <span class="ft-dashboard-bar-track"><span class="ft-dashboard-bar-fill" style="height: {{ $day['count'] ? max(8, round($day['count'] / $maxDailyVolume * 100)) : 0 }}%"></span></span>
                        <span class="ft-dashboard-bar-label">{{ $day['date'] }}</span>
                    </div>
                @endforeach
            </div>
        </section>
        <section class="ft-dashboard-panel" aria-labelledby="today-title">
            <div class="ft-dashboard-panel-heading"><div><h3 id="today-title">Resumo de hoje</h3><p>Atividade registrada nesta organização</p></div><span class="ft-dashboard-panel-icon"><i class="bi bi-activity" aria-hidden="true"></i></span></div>
            <div class="ft-dashboard-summary-row"><span><i class="bi bi-chat-left-text" aria-hidden="true"></i> Mensagens hoje</span><strong>{{ number_format((int) $messagesToday->total, 0, ',', '.') }}</strong></div>
            <div class="ft-dashboard-summary-row"><span><i class="bi bi-arrow-down-left" aria-hidden="true"></i> Recebidas</span><strong>{{ number_format((int) $messagesToday->inbound, 0, ',', '.') }}</strong></div>
            <div class="ft-dashboard-summary-row"><span><i class="bi bi-arrow-up-right" aria-hidden="true"></i> Enviadas</span><strong>{{ number_format((int) $messagesToday->outbound, 0, ',', '.') }}</strong></div>
            <div class="ft-dashboard-summary-row"><span><i class="bi bi-check2-circle" aria-hidden="true"></i> Atendimentos encerrados</span><strong>{{ number_format($closedToday, 0, ',', '.') }}</strong></div>
        </section>
    </div>

    <div class="ft-dashboard-section-heading"><div><span>INTEGRAÇÕES</span><h2>Canais do WhatsApp</h2></div><a href="{{ route('settings.whatsapp-instances.index') }}">Gerenciar canais <i class="bi bi-arrow-right" aria-hidden="true"></i></a></div>
    <div class="ft-dashboard-channels">
        <div class="ft-dashboard-channel-total"><span>Canais conectados</span><strong>{{ number_format($activeChannels, 0, ',', '.') }}</strong><small>Números ativos para atendimento</small></div>
        <div class="ft-dashboard-channel"><span class="ft-dashboard-channel-icon"><i class="bi bi-facebook" aria-hidden="true"></i></span><div><strong>Meta / Cloud API</strong><small>{{ (int) ($channelCounts['whatsapp_cloud_api'] ?? 0) }} conectado(s)</small></div><span class="ft-dashboard-status {{ $metaAllowed ? ($metaReady ? 'is-ok' : 'is-warning') : 'is-muted' }}">{{ ! $metaAllowed ? 'Não liberado' : ($metaReady ? 'Disponível' : 'Configuração pendente') }}</span></div>
        <div class="ft-dashboard-channel"><span class="ft-dashboard-channel-icon"><i class="bi bi-qr-code" aria-hidden="true"></i></span><div><strong>Evolution / QR</strong><small>{{ (int) ($channelCounts['evolution_go'] ?? 0) }} conectado(s)</small></div><span class="ft-dashboard-status {{ $evolutionAllowed ? 'is-ok' : 'is-muted' }}">{{ $evolutionAllowed ? 'Liberado' : 'Não liberado' }}</span></div>
    </div>
    @if(! $metaAllowed)
        <p class="ft-dashboard-channel-note">A opção Meta não aparecerá na conexão enquanto o entitlement <code>whatsapp_meta</code> não estiver liberado para esta organização no snapshot válido do ERPRO.</p>
    @elseif(! $metaReady)
        <p class="ft-dashboard-channel-note">A licença permite Meta, mas a configuração global do Embedded Signup está incompleta ou desativada. Peça ao administrador da plataforma para revisá-la.</p>
    @endif

    <div class="ft-dashboard-section-heading"><div><span>ACOMPANHAMENTO</span><h2>Atendimentos recentes</h2></div><a href="{{ route('conversations.index') }}">Ver todos <i class="bi bi-arrow-right" aria-hidden="true"></i></a></div>
    <section class="ft-dashboard-panel ft-dashboard-recent" aria-label="Atendimentos recentes">
        @forelse($recentConversations as $conversation)
            <a class="ft-dashboard-recent-row" href="{{ route('conversations.show', $conversation) }}">
                <span class="ft-dashboard-recent-avatar"><i class="bi bi-person" aria-hidden="true"></i></span>
                <span class="ft-dashboard-recent-main"><strong>{{ $conversation->contact?->name ?? 'Contato' }}</strong><small>Atendimento #{{ $conversation->id }} · {{ \App\Models\Conversation::statusLabel($conversation->status) }}</small></span>
                <span class="ft-dashboard-recent-meta">{{ $conversation->last_message_at?->format('d/m H:i') ?? 'Sem mensagem' }}@if($conversation->unread_count > 0)<b>{{ $conversation->unread_count }} não lida(s)</b>@endif</span>
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
        @empty
            <div class="ft-empty-state"><i class="bi bi-chat-dots" aria-hidden="true"></i><strong>Nenhum atendimento registrado</strong><p>As conversas recentes aparecerão aqui quando a operação começar.</p></div>
        @endforelse
    </section>
</div>
@endsection
