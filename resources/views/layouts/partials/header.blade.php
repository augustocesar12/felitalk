@php
    $topbarUser = auth()->user();
    $recentNotifications = $topbarUser?->notifications()->latest()->limit(6)->get() ?? collect();
    $unreadNotificationsCount = $topbarUser?->unreadNotifications()->count() ?? 0;
@endphp

<div id="topbar">
    <button class="topbar-btn sidebar-toggle-btn" onclick="toggleSidebar()" type="button" aria-label="Exibir ou ocultar menu lateral" title="Exibir ou ocultar menu lateral">
        <i class="bi bi-layout-sidebar-inset"></i>
    </button>
    <div class="topbar-breadcrumb">
        <span>Portal Escolar</span>
        <i class="bi bi-chevron-right" style="font-size:10px;"></i>
        <span class="page-title">@yield('title', 'Painel')</span>
    </div>
    <div class="topbar-actions">
        @auth
            <div class="dropdown">
                <button class="topbar-btn position-relative" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notificacoes">
                    <i class="bi bi-bell"></i>
                    @if($unreadNotificationsCount > 0)
                        <span class="notification-badge">{{ $unreadNotificationsCount > 99 ? '99+' : $unreadNotificationsCount }}</span>
                    @endif
                </button>
                <div class="dropdown-menu dropdown-menu-end p-0" style="width:min(420px, calc(100vw - 32px));border-radius:18px;overflow:hidden;">
                    <div style="padding:16px 18px;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;gap:12px;">
                        <div>
                            <div style="font-size:15px;font-weight:700;">Notificacoes</div>
                            <div style="font-size:12px;color:#64748b;">Avisos internos do portal</div>
                        </div>
                        <a href="{{ route('notifications.index') }}" style="font-size:12px;text-decoration:none;">Ver todas</a>
                    </div>
                    @forelse($recentNotifications as $notification)
                        <a href="{{ route('notifications.open', $notification->id) }}" class="dropdown-item" style="padding:14px 18px;white-space:normal;border-bottom:1px solid #eef2f7;background:{{ $notification->read_at ? '#fff' : '#f8fbff' }};">
                            <div style="font-size:13px;font-weight:700;">{{ $notification->data['title'] ?? 'Notificacao' }}</div>
                            <div style="font-size:12px;color:#64748b;line-height:1.5;margin-top:4px;">{{ $notification->data['message'] ?? '' }}</div>
                        </a>
                    @empty
                        <div style="padding:18px;color:#64748b;font-size:13px;">Nenhuma notificacao no momento.</div>
                    @endforelse
                </div>
            </div>
        @endauth
    </div>
</div>
