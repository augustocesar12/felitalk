@php
    $topbarUser = auth()->user();
    $recentNotifications = $topbarUser?->notifications()->latest()->limit(6)->get() ?? collect();
    $unreadNotificationsCount = $topbarUser?->unreadNotifications()->count() ?? 0;
    $browserNotificationTest = session('browser_notification_test');
@endphp

<div id="topbar">
    <button class="topbar-btn sidebar-toggle-btn" onclick="toggleSidebar()" type="button" aria-label="Exibir ou ocultar menu lateral" aria-controls="sidebar" aria-expanded="false" title="Exibir ou ocultar menu lateral">
        <i class="bi bi-layout-sidebar-inset"></i>
    </button>
    <div class="topbar-breadcrumb">
        <span>{{ auth()->user()?->organization?->name ?? 'FeliTalk' }}</span>
        <i class="bi bi-chevron-right" style="font-size:10px;"></i>
        <span class="page-title">@yield('title', 'Painel')</span>
    </div>
    <div class="topbar-actions">
        @auth
            <div class="dropdown">
                <button id="portalNotificationsButton" class="topbar-btn position-relative" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notificacoes">
                    <i class="bi bi-bell"></i>
                    @if($unreadNotificationsCount > 0)
                        <span id="portalNotificationsBadge" class="notification-badge">{{ $unreadNotificationsCount > 99 ? '99+' : $unreadNotificationsCount }}</span>
                    @endif
                </button>
                <div class="dropdown-menu dropdown-menu-end p-0" style="width:min(420px, calc(100vw - 32px));border-radius:18px;overflow:hidden;">
                    <div style="padding:16px 18px;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;gap:12px;">
                        <div>
                            <div style="font-size:15px;font-weight:700;">Notificacoes</div>
                            <div id="portalNotificationsSubtitle" style="font-size:12px;color:#64748b;">Avisos internos do portal</div>
                        </div>
                        <a href="{{ route('notifications.index') }}" style="font-size:12px;text-decoration:none;">Ver todas</a>
                    </div>
                    <div class="p-3 border-bottom" id="attendanceAlertPreferences">
                        <strong>Alertas de atendimento neste navegador</strong>
                        <label class="d-block"><input type="checkbox" id="attendanceVisualAlerts"> Avisos visuais e contador na aba</label>
                        <label class="d-block"><input type="checkbox" id="attendanceSoundAlerts"> Som de novas mensagens e atendimentos</label>
                        <label class="d-block mt-2" for="attendanceSoundVolume">Volume do FeliTalk: <span id="attendanceVolumeValue">65%</span></label>
                        <input type="range" class="form-range" id="attendanceSoundVolume" min="10" max="100" step="5" value="65">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="attendanceSoundTest">Testar som FeliTalk</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="attendanceBrowserAlerts">Ativar avisos do navegador</button>
                        <small class="d-block mt-1" id="attendanceNativeStatus" role="status"></small>
                        <small class="d-block" id="attendancePollStatus" role="status">Aguardando consulta de alertas…</small>
                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="attendanceNativeTest">Testar popup nativo agora</button>
                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="attendanceTestAlerts">Testar alertas em 5 segundos</button>
                        <small class="d-block" id="attendanceAlertHint" role="status" aria-live="polite"></small>
                    </div>
                    <div
                        id="portalNotificationsList"
                        data-poll-url="{{ route('notifications.poll') }}"
                        data-index-url="{{ route('notifications.index') }}"
                    >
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
            </div>
        @endauth
    </div>
</div>

@auth
    @push('scripts')
        <script>
            (function () {
                const list = document.getElementById('portalNotificationsList');
                const button = document.getElementById('portalNotificationsButton');
                let badge = document.getElementById('portalNotificationsBadge');
                const subtitle = document.getElementById('portalNotificationsSubtitle');
                const accountScope = @json(auth()->user()->organization_id . ':' . auth()->id());
                const lastPollStorageKey = 'erpro.portalNotificationsLastPollAt:' + accountScope;
                const shownNotificationsStorageKey = 'erpro.portalNotificationsShownIds:' + accountScope;
                const permissionPromptStorageKey = 'erpro.browserNotificationPromptedAt:' + accountScope;
                const preferencesKey = 'felitalk.attendancePreferences:' + accountScope;
                const readPreference = () => { try { return JSON.parse(localStorage.getItem(preferencesKey)||'{}')||{}; } catch(_) { return {}; } };
                let preferences = readPreference();
                let attendanceCursor = null;
                const attendanceCursorKey = 'felitalk.attendanceCursor:' + accountScope;
                try { const saved = sessionStorage.getItem(attendanceCursorKey); if (saved !== null && /^\d+$/.test(saved)) attendanceCursor = Number(saved); } catch (_) {}
                let polling = false;
                const visual = document.getElementById('attendanceVisualAlerts');
                const sound = document.getElementById('attendanceSoundAlerts');
                const browser = document.getElementById('attendanceBrowserAlerts');
                const hint = document.getElementById('attendanceAlertHint');
                const testAlerts = document.getElementById('attendanceTestAlerts');
                const nativeStatus = document.getElementById('attendanceNativeStatus');
                const nativeTest = document.getElementById('attendanceNativeTest');
                const volume = document.getElementById('attendanceSoundVolume');
                const volumeValue = document.getElementById('attendanceVolumeValue');
                const soundTest = document.getElementById('attendanceSoundTest');
                const pollStatus = document.getElementById('attendancePollStatus');
                let audioContext = null;
                let lastSoundAt = -Infinity;
                let previewTimer = null;
                function soundVolume() {
                    const value = Number(preferences.volume ?? 65);
                    return Number.isFinite(value) ? Math.min(100, Math.max(10, value)) : 65;
                }
                const savePreferences = () => { try { localStorage.setItem(preferencesKey, JSON.stringify(preferences)); } catch(_) {} };
                function updatePreferences() {
                    visual.checked = preferences.visual === true;
                    sound.checked = preferences.sound === true;
                    volume.value = String(soundVolume());
                    volumeValue.textContent = soundVolume() + '%';
                    browser.textContent = preferences.browser === true ? 'Desativar avisos do navegador' : 'Ativar avisos do navegador';
                    const permission = !window.isSecureContext || !('Notification' in window) ? 'indisponível' :
                        ({ granted: 'concedida', denied: 'bloqueada', default: 'não concedida' }[Notification.permission] || 'desconhecida');
                    nativeStatus.textContent = 'Permissão do navegador: ' + permission + ' · Avisos no FeliTalk: ' + (preferences.browser === true ? 'ativados' : 'desativados');
                }
                async function unlockAudio() {
                    try {
                        const Audio = window.AudioContext || window.webkitAudioContext;
                        if (!Audio) throw new Error('unsupported');
                        audioContext ||= new Audio();
                        await audioContext.resume();
                        return audioContext.state === 'running';
                    } catch (_) { hint.textContent = 'Som indisponível neste navegador; avisos visuais continuam disponíveis.'; return false; }
                }
                function playAlert(preview = false) {
                    if (!audioContext || audioContext.state !== 'running') {
                        hint.textContent = 'Para ouvir sons, interaja com a página ou marque a opção novamente.';
                        return false;
                    }
                    try {
                        const start = audioContext.currentTime;
                        // Original FeliTalk mnemonic, smooth envelope, no overlapping bursts.
                        if (!preview && start - lastSoundAt < 0.9) return true;
                        if (start - lastSoundAt < 0.75) return false;
                        const level = 0.28 * soundVolume() / 100;
                        const notes = [[587.33, 0, 0.13], [739.99, 0.15, 0.13], [880, 0.30, 0.16], [739.99, 0.48, 0.25]];
                        for (const [frequency, offset, duration] of notes) {
                            const oscillator = audioContext.createOscillator(), gain = audioContext.createGain();
                            const at = start + offset;
                            oscillator.type = 'triangle';
                            oscillator.frequency.value = frequency;
                            gain.gain.setValueAtTime(0.0001, at);
                            gain.gain.linearRampToValueAtTime(level, at + 0.018);
                            gain.gain.exponentialRampToValueAtTime(0.0001, at + duration);
                            oscillator.connect(gain);
                            gain.connect(audioContext.destination);
                            oscillator.onended = () => { oscillator.disconnect(); gain.disconnect(); };
                            oscillator.start(at); oscillator.stop(at + duration + 0.01);
                        }
                        lastSoundAt = start;
                        return true;
                    } catch (_) { hint.textContent = 'Não foi possível reproduzir o som FeliTalk.'; return false; }
                }
                visual.onchange = () => { preferences.visual = visual.checked; savePreferences(); if(!visual.checked&&!document.querySelector('.atende-conversation-list')) document.title=document.title.replace(/^\(\d+\)\s+/, ''); };
                sound.onchange = () => { preferences.sound = sound.checked; savePreferences(); if (sound.checked) void unlockAudio(); };
                volume.oninput = () => { preferences.volume = Number(volume.value); savePreferences(); volumeValue.textContent = soundVolume() + '%'; };
                soundTest.onclick = () => {
                    void unlockAudio().then(ready => { if (ready && playAlert(true)) hint.textContent = 'Som FeliTalk solicitado. Ajuste o volume como desejar.'; });
                };
                browser.onclick = async () => {
                    if (preferences.browser) { preferences.browser=false;savePreferences();updatePreferences();return; }
                    if (!('Notification' in window) || !window.isSecureContext) { hint.textContent='Avisos nativos indisponíveis; use os avisos visuais.';return; }
                    try { preferences.browser=(await Notification.requestPermission())==='granted'; savePreferences();updatePreferences(); if(!preferences.browser)hint.textContent='Permissão não concedida.'; }
                    catch (_) { hint.textContent='Não foi possível solicitar permissão.'; }
                };
                nativeTest.onclick = () => {
                    if (preferences.sound) void unlockAudio().then(ready => { if (ready) playAlert(true); });
                    // Explicit, local diagnostic; never grants persistent opt-in.
                    const started = showNativeNotification({
                        id: 'attendance-native-preview-' + Date.now(),
                        category: 'mensagem',
                        preview: true,
                    }, true, true);
                    if (!started) hint.textContent = 'Popup não iniciado. Verifique a permissão e o contexto seguro do navegador.';
                };
                window.addEventListener('focus', updatePreferences);
                testAlerts.onclick = () => {
                    if (!preferences.visual && !preferences.sound && !preferences.browser) {
                        hint.textContent = 'Ative pelo menos um tipo de alerta antes do teste.';
                        return;
                    }
                    if (previewTimer !== null) return;
                    testAlerts.disabled = true;
                    if (preferences.sound) void unlockAudio();
                    hint.textContent = 'Teste agendado. Minimize a janela agora; o navegador pode atrasar o timer em segundo plano.';
                    previewTimer = window.setTimeout(async () => {
                        try {
                            const nativeReady = preferences.browser && 'Notification' in window
                                && window.isSecureContext && Notification.permission === 'granted';
                            const result = await showBrowserNotifications([{
                                id: 'attendance-preview-' + Date.now(),
                                category: 'mensagem',
                                title: 'Teste de alertas FeliTalk',
                                preview: true,
                            }]);
                            if (result?.nativeStarted === true) return;
                            hint.textContent = preferences.browser && !nativeReady
                                ? 'Teste concluído. Aviso nativo indisponível: verifique a permissão do navegador.'
                                : preferences.browser && result?.nativeStarted !== true
                                    ? 'Teste concluído sem iniciar o popup nativo. Verifique o diagnóstico.'
                                : preferences.sound && audioContext?.state !== 'running'
                                    ? 'Teste concluído. Som indisponível: interaja com a página e tente novamente.'
                                    : 'Teste disparado. Confirme se viu e ouviu os alertas habilitados.';
                        } catch (_) {
                            hint.textContent = 'Não foi possível concluir o teste de alertas.';
                        } finally {
                            previewTimer = null;
                            testAlerts.disabled = false;
                        }
                    }, 5000);
                };
                document.addEventListener('pointerdown', () => { if (preferences.sound === true && audioContext?.state !== 'running') void unlockAudio(); });
                document.addEventListener('keydown', () => { if (preferences.sound === true && audioContext?.state !== 'running') void unlockAudio(); });
                window.addEventListener('storage',event=>{if(event.key===preferencesKey){preferences=readPreference();updatePreferences();}});
                updatePreferences();
                const immediateNotificationTest = @json($browserNotificationTest);
                const notificationChannel = 'BroadcastChannel' in window
                    ? new BroadcastChannel('felitalk.portal-notifications:' + accountScope)
                    : null;

                if (!list) {
                    return;
                }

                const storedLastPollAt = sessionStorage.getItem(lastPollStorageKey);
                let lastPolledAt = storedLastPollAt || new Date(Date.now() - 30000).toISOString();
                let permissionPrompted = localStorage.getItem(permissionPromptStorageKey) === '1';

                function readShownNotificationIds() {
                    try {
                        const parsed = JSON.parse(localStorage.getItem(shownNotificationsStorageKey) || '[]');

                        return Array.isArray(parsed) ? parsed.map(String) : [];
                    } catch (error) {
                        return [];
                    }
                }

                function claimNotificationIdLocally(id) {
                    const normalizedId = String(id);
                    const ids = readShownNotificationIds();

                    if (ids.includes(normalizedId)) {
                        return false;
                    }

                    ids.push(normalizedId);
                    localStorage.setItem(shownNotificationsStorageKey, JSON.stringify(ids.slice(-50)));
                    notificationChannel?.postMessage({ type: 'shown', id: normalizedId });

                    return true;
                }

                async function claimNotificationId(id) {
                    if (navigator.locks?.request) {
                        return navigator.locks.request(
                            'felitalk.portal-notification-claim:' + accountScope,
                            () => claimNotificationIdLocally(id),
                        );
                    }

                    return claimNotificationIdLocally(id);
                }

                notificationChannel?.addEventListener('message', (event) => {
                    if (event.data?.type !== 'shown' || !event.data.id) {
                        return;
                    }

                    const ids = readShownNotificationIds();
                    const normalizedId = String(event.data.id);

                    if (!ids.includes(normalizedId)) {
                        ids.push(normalizedId);
                        localStorage.setItem(shownNotificationsStorageKey, JSON.stringify(ids.slice(-50)));
                    }
                });

                function escapeHtml(value) {
                    return String(value ?? '')
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#039;');
                }

                function renderNotificationItem(item) {
                    const background = item.read_at ? '#fff' : '#f8fbff';

                    return `
                        <a href="${escapeHtml(item.url)}" class="dropdown-item" style="padding:14px 18px;white-space:normal;border-bottom:1px solid #eef2f7;background:${background};">
                            <div style="font-size:13px;font-weight:700;">${escapeHtml(item.title || 'Notificacao')}</div>
                            <div style="font-size:12px;color:#64748b;line-height:1.5;margin-top:4px;">${escapeHtml(item.message || '')}</div>
                        </a>
                    `;
                }

                function updateBadge(unreadCount) {
                    if (badge) {
                        badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
                        badge.style.display = unreadCount > 0 ? '' : 'none';
                    } else if (unreadCount > 0 && button) {
                        const badgeElement = document.createElement('span');
                        badgeElement.id = 'portalNotificationsBadge';
                        badgeElement.className = 'notification-badge';
                        badgeElement.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
                        button.appendChild(badgeElement);
                        badge = badgeElement;
                    }

                    if (subtitle) {
                        subtitle.textContent = unreadCount > 0
                            ? `Voce tem ${unreadCount} notificacao${unreadCount > 1 ? 'es' : ''} nao lida${unreadCount > 1 ? 's' : ''}.`
                            : 'Avisos internos do portal';
                    }
                }

                function updateList(items) {
                    if (!Array.isArray(items) || items.length === 0) {
                        list.innerHTML = '<div style="padding:18px;color:#64748b;font-size:13px;">Nenhuma notificacao no momento.</div>';
                        return;
                    }

                    list.innerHTML = items.map(renderNotificationItem).join('');
                }

                function maybeAskBrowserPermission() {
                    if (!('Notification' in window) || permissionPrompted || Notification.permission !== 'default') {
                        return;
                    }

                    if (typeof Swal === 'undefined') {
                        permissionPrompted = true;
                        localStorage.setItem(permissionPromptStorageKey, '1');
                        Notification.requestPermission();
                        return;
                    }

                    Swal.fire({
                        icon: 'info',
                        title: 'Ativar notificacoes do navegador?',
                        text: 'Assim voce recebe aviso quando um novo atendimento ou transferencia chegar ao seu setor.',
                        showCancelButton: true,
                        confirmButtonText: 'Ativar',
                        cancelButtonText: 'Agora nao',
                        confirmButtonColor: '#2563eb',
                        cancelButtonColor: '#94a3b8',
                    }).then((result) => {
                        if (result.isConfirmed) {
                            permissionPrompted = true;
                            localStorage.setItem(permissionPromptStorageKey, '1');
                            Notification.requestPermission();
                        }
                    });
                }

                function showPortalToast(title, message, url) {
                    if (typeof Swal === 'undefined') {
                        return;
                    }

                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'info',
                        title: title || 'Notificacao',
                        text: message || '',
                        showConfirmButton: Boolean(url),
                        confirmButtonText: url ? 'Abrir' : 'Ok',
                        timer: url ? undefined : 5000,
                        timerProgressBar: !url,
                    }).then((result) => {
                        if (result.isConfirmed && url) {
                            window.location.href = url;
                        }
                    });
                }

                function canPresentAttendance() {
                    return (preferences.browser === true && window.isSecureContext && 'Notification' in window && Notification.permission === 'granted')
                        || (preferences.sound === true && audioContext?.state === 'running')
                        || (preferences.visual === true && document.visibilityState !== 'hidden');
                }

                function showNativeNotification(item, attendance, diagnostic = false) {
                    if (!window.isSecureContext || !('Notification' in window) || Notification.permission !== 'granted') return false;
                    try {
                        const notification = new Notification(item.preview === true ? 'FeliTalk — teste de alerta' : (attendance ? 'FeliTalk — novo aviso' : (item.title || 'Notificacao')), {
                            body: item.preview === true ? 'Este é um teste de notificação.' : (attendance ? 'Abra o FeliTalk para consultar.' : (item.message || '')),
                            tag: String(item.id),
                            icon: '/favicon.ico',
                        });
                        notification.onclick = function () {
                            window.focus();
                            notification.close();
                            if (item.direct_url) window.location.href = item.direct_url;
                        };
                        notification.onerror = function () {
                            hint.textContent = 'O navegador reportou uma falha ao exibir o popup nativo.';
                            if (!diagnostic && (!attendance || preferences.visual)) {
                                showPortalToast(item.title, attendance ? 'Abra o atendimento para consultar.' : item.message, item.direct_url);
                            }
                        };
                        if (item.preview === true) {
                            hint.textContent = 'Popup solicitado ao navegador. Confirme a exibição no sistema operacional.';
                            notification.onshow = () => { hint.textContent = 'O navegador reportou exibição do popup. Confirme se apareceu na tela.'; };
                        }
                        return true;
                    } catch (_) {
                        hint.textContent = 'Não foi possível criar o popup nativo neste navegador.';
                        return false;
                    }
                }

                async function showBrowserNotifications(items, forceToastFallback = false) {
                    let nativeStarted = false;
                    let deferred = false;
                    if (!Array.isArray(items)) {
                        return;
                    }

                    for (const item of items) {
                        const attendance = ['mensagem', 'atendimento', 'transferencia'].includes(item?.category);
                        if (attendance && !preferences.visual && !preferences.sound && !preferences.browser) continue;
                        if (attendance && item.preview !== true && !canPresentAttendance()) {
                            deferred = true;
                            continue;
                        }
                        if (!item?.id || (item.preview !== true && !(await claimNotificationId(item.id)))) {
                            continue;
                        }

                        if (attendance && preferences.sound) playAlert(item.preview === true);
                        if (!forceToastFallback && (!attendance || preferences.browser === true)
                            && showNativeNotification(item, attendance)) {
                            nativeStarted = true;
                            continue;
                        }

                        if (!attendance || preferences.visual) showPortalToast(item.title, attendance ? 'Abra o atendimento para consultar.' : item.message, item.direct_url);
                    }
                    return { nativeStarted, deferred };
                }

                async function pollNotifications() {
                    if (polling) return;
                    polling = true;
                    try {
                        const url = new URL(list.dataset.pollUrl, window.location.origin);
                        url.searchParams.set('since', lastPolledAt);
                        if (attendanceCursor !== null) url.searchParams.set('attendance_cursor', attendanceCursor);

                        const response = await fetch(url.toString(), {
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest',
                                'Accept': 'application/json',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok) {
                            pollStatus.textContent = 'Consulta de alertas falhou (HTTP ' + response.status + ').';
                            return;
                        }

                        const data = await response.json();
                        updateBadge(Number(data.unread_count || 0));
                        updateList(data.recent_notifications || []);
                        const alerts = data.new_notifications || [];
                        const arrivals = new Set(alerts.filter(i=>['atendimento','transferencia'].includes(i.category)).map(i=>String(i.conversation_id)));
                        const events = (data.attendance?.events || []).filter(i=>!arrivals.has(String(i.conversation_id)));
                        if(preferences.visual && !document.querySelector('.atende-conversation-list')){
                            const count=Number(data.attendance?.unread_count||0);
                            const clean=document.title.replace(/^\(\d+\)\s+/, '');
                            document.title=count>0?'('+count+') '+clean:clean;
                        }
                        const presentation = await showBrowserNotifications([...alerts,...events]);
                        // Retry recent events on focus/next poll when no enabled channel could present them.
                        if (!presentation?.deferred) {
                            attendanceCursor = data.attendance?.cursor ?? attendanceCursor;
                            lastPolledAt = data.polled_at || new Date().toISOString();
                            try {
                                sessionStorage.setItem(lastPollStorageKey, lastPolledAt);
                                if (attendanceCursor !== null) sessionStorage.setItem(attendanceCursorKey, String(attendanceCursor));
                            } catch (_) {}
                        }
                        pollStatus.textContent = 'Última consulta: ' + new Date().toLocaleTimeString('pt-BR')
                            + ' · eventos recebidos: ' + (alerts.length + events.length)
                            + (presentation?.deferred ? ' · aguardando canal de alerta disponível' : '');
                    } catch (error) {
                        pollStatus.textContent = 'Falha ao consultar/processar alertas. Nova tentativa automática.';
                        console.warn('Falha ao atualizar notificacoes do portal.', error);
                    } finally { polling = false; }
                }

                // Native permission is requested only through the explicit preference button.
                if (immediateNotificationTest?.title) {
                    showBrowserNotifications([{
                        id: `test-${Date.now()}`,
                        title: immediateNotificationTest.title,
                        message: immediateNotificationTest.message,
                        direct_url: immediateNotificationTest.url || null,
                    }], !window.isSecureContext || !('Notification' in window));
                }
                pollNotifications();
                window.setInterval(pollNotifications, 20000);
                window.addEventListener('focus', pollNotifications);
                window.addEventListener('online', pollNotifications);
                document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') pollNotifications(); });
            })();
        </script>
    @endpush
@endauth
