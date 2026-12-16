@extends('layouts.painel')
@section('title', 'Notificacoes')

@section('content')
<div class="page-header">
    <div>
        <h1>Notificacoes</h1>
        <p>Acompanhe avisos internos do portal sem depender de um modulo no menu lateral.</p>
    </div>
    <form method="POST"
          action="{{ route('notifications.read-all') }}"
          data-swal-confirm="true"
          data-swal-icon="question"
          data-swal-title="Marcar notificacoes como lidas?"
          data-swal-text="Todos os avisos visiveis nesta conta serao marcados como lidos."
          data-swal-confirm-button="Sim, marcar">
        @csrf
        <button type="submit" class="btn-outline-erpro">
            <i class="bi bi-check2-all"></i> Marcar tudo como lido
        </button>
    </form>
</div>

<div class="erpro-card mb-3">
    <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
        <strong>Mensagens não lidas ({{ $attendanceInbox['unread_count'] }})</strong>
        @if($attendanceInbox['unread_count'] > 0)
            <a href="{{ route('conversations.index', ['filter' => 'unread']) }}">Ver atendimentos</a>
        @endif
    </div>
    @forelse($attendanceInbox['items'] as $item)
        <a href="{{ $item['url'] }}" class="d-block py-2 border-bottom text-decoration-none">
            <strong>{{ $item['title'] }}</strong>
            <div class="small text-muted">{{ $item['message'] }}</div>
        </a>
    @empty
        <p class="small text-muted mb-0">Nenhuma mensagem não lida.</p>
    @endforelse
</div>
<h2 class="h6">Avisos internos</h2>
<div id="notificationsListBlock" class="erpro-card" style="padding:0;">
    @forelse($notifications as $notification)
        @php
            $tone = $notification->data['tone'] ?? 'blue';
        @endphp
        <a href="{{ route('notifications.open', $notification->id) }}" style="display:block;padding:18px 20px;border-bottom:1px solid #e5e7eb;text-decoration:none;color:inherit;background:{{ $notification->read_at ? '#fff' : '#f8fbff' }};">
            <div style="display:flex;justify-content:space-between;gap:16px;align-items:flex-start;">
                <div style="min-width:0;">
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <span class="status-badge status-{{ $tone }}">{{ ucfirst($notification->data['category'] ?? 'aviso') }}</span>
                        @if(!$notification->read_at)
                            <span class="status-badge status-green">Novo</span>
                        @endif
                    </div>
                    <div style="font-size:16px;font-weight:700;margin-top:8px;">{{ $notification->data['title'] ?? 'Notificacao' }}</div>
                    <div style="font-size:14px;color:#475569;margin-top:4px;line-height:1.6;">{{ $notification->data['message'] ?? '' }}</div>
                </div>
                <div style="font-size:12px;color:#64748b;white-space:nowrap;">{{ $notification->created_at?->format('d/m/Y H:i') }}</div>
            </div>
        </a>
    @empty
        <div style="padding:28px 20px;color:#64748b;">Nenhuma notificacao encontrada.</div>
    @endforelse
</div>

<div style="margin-top:16px;">
    {{ $notifications->links() }}
</div>
@endsection
