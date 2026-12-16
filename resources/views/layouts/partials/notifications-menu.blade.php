@php
    $notificationUser = auth()->user();
    $recentNotifications = $notificationUser->notifications()->latest()->limit(6)->get();
    $unreadNotificationsCount = $notificationUser->unreadNotifications()->count();
    $attendanceInbox = app(\App\Services\Notifications\AttendanceNotificationInbox::class)->forUser($notificationUser);
    $notificationTotal = $unreadNotificationsCount + $attendanceInbox['unread_count'];
@endphp
<div class="dropdown ft-notifications-menu">
    <a id="portalNotificationsButton" class="topbar-btn position-relative" href="{{ route('notifications.index') }}" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notificações">
        <i class="bi bi-bell"></i>
        @if($notificationTotal > 0)
            <span id="portalNotificationsBadge" class="notification-badge">{{ $notificationTotal > 99 ? '99+' : $notificationTotal }}</span>
        @endif
    </a>
    <div class="dropdown-menu dropdown-menu-end p-0" style="width:min(420px, calc(100vw - 32px));border-radius:18px;max-height:70vh;overflow:auto;">
        <div style="padding:16px 18px;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;gap:12px;">
            <div>
                <div style="font-size:15px;font-weight:700;">Notificações</div>
                <div id="portalNotificationsSubtitle" style="font-size:12px;color:#64748b;">{{ $attendanceInbox['unread_count'] }} mensagens não lidas · {{ $unreadNotificationsCount }} avisos não lidos</div>
            </div>
            <a href="{{ route('notifications.index') }}" style="font-size:12px;text-decoration:none;">Ver todas</a>
        </div>
        <a href="{{ route('settings.notifications.edit') }}" class="dropdown-item py-2 border-bottom"><i class="bi bi-gear me-2"></i> Configurar notificações</a>
        <div class="px-3 py-2 fw-semibold small border-bottom">Mensagens não lidas</div>
        <div id="portalAttendanceList">
            @forelse($attendanceInbox['items'] as $item)
                <a href="{{ $item['url'] }}" class="dropdown-item py-2 px-3 border-bottom" style="white-space:normal;background:#f8fbff;">
                    <strong class="small">{{ $item['title'] }}</strong>
                    <div class="small text-muted">{{ $item['message'] }}</div>
                </a>
            @empty
                <div class="px-3 py-2 small text-muted">Nenhuma mensagem não lida.</div>
            @endforelse
        </div>
        <div class="px-3 py-2 fw-semibold small border-bottom">Avisos internos</div>
        <div id="portalNotificationsList" data-poll-url="{{ route('notifications.poll') }}" data-index-url="{{ route('notifications.index') }}">
            @forelse($recentNotifications as $notification)
                <a href="{{ route('notifications.open', $notification->id) }}" class="dropdown-item" style="padding:14px 18px;white-space:normal;border-bottom:1px solid #eef2f7;background:{{ $notification->read_at ? '#fff' : '#f8fbff' }};">
                    <div style="font-size:13px;font-weight:700;">{{ $notification->data['title'] ?? 'Notificação' }}</div>
                    <div style="font-size:12px;color:#64748b;line-height:1.5;margin-top:4px;">{{ $notification->data['message'] ?? '' }}</div>
                </a>
            @empty
                <div class="px-3 py-2 small text-muted">Nenhum aviso interno.</div>
            @endforelse
        </div>
    </div>
</div>
