@extends(($embeddedGrant ?? null) ? 'layouts.embedded' : 'layouts.painel')
@section('title', 'Atendimento')
@section('body-class', 'conversation-workspace')

@push('head-scripts')
@vite('resources/js/app.js', 'realtime-build')
@endpush

@section('content')
@php
    $workspaceStats = [
        'all' => $conversations->count(),
        'unread' => $conversations->sum('unread_count'),
        'mine' => $conversations->where('assigned_user_id', auth()->id())->count(),
        'waiting' => $conversations->where('status', 'waiting')->count(),
    ];
    $contactInitials = collect(preg_split('/\s+/', trim($displayName)))
        ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
@endphp

<div class="atende-workspace">
    <span class="visually-hidden">Visibilidade do historico do atendimento</span>
    @if(! $embeddedGrant)
    @include('conversations.partials.workspace-list', [
        'activeConversationId' => $conversation->id,
        'canStartConversation' => false,
        'search' => '',
        'filter' => 'all',
    ])
    @endif

    <section class="atende-chat" aria-label="Conversa com {{ $displayName }}">
        <header class="atende-chat-header">
            <span class="atende-avatar tone-2">{{ $contactInitials ?: 'C' }}</span>
            <div class="atende-chat-heading">
                <strong>{{ $displayName }}</strong>
                <span>{{ $conversation->assignedUser?->name ? 'Responsavel: ' . $conversation->assignedUser->name : 'Aguardando responsavel' }} · {{ $conversation->currentDepartment?->name }}</span>
            </div>
            <span id="conversationStatusBadge" class="atende-sla" data-status-code="{{ $conversation->status }}">{{ $conversation->status === 'waiting' ? 'Aguardando' : \App\Models\Conversation::statusLabel($conversation->status) }}</span>
            @if(! $embeddedGrant)
            <button type="button" class="atende-icon-button" aria-label="Ligar" title="Ligar"><i class="bi bi-telephone"></i></button>
            <button type="button" class="atende-icon-button" aria-label="Buscar na conversa" title="Buscar na conversa"><i class="bi bi-search"></i></button>
            @else
            <button type="button" class="atende-icon-button" id="embedContextToggle" aria-label="Contexto do cliente" aria-expanded="false"><i class="bi bi-person-lines-fill"></i></button>
            @endif
            @if($canTransfer)
            <button type="button" class="atende-icon-button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="department" aria-label="Mais acoes" title="Mais acoes"><i class="bi bi-three-dots"></i></button>
            @endif
        </header>

        <div class="message-thread" id="messageThread">
            <div class="atende-day-divider">Hoje</div>
            @forelse($visibleMessages as $message)
                @if($lastViewedInboundMessageId && $message->id === $lastViewedInboundMessageId)
                    <div class="viewed-marker" id="lastViewedInboundMarker" data-viewed-after-message-id="{{ $message->id }}">
                        <span>Mensagens visualizadas</span>
                    </div>
                @endif
                @include($embeddedGrant ? 'embed.message' : 'conversations.partials.message-bubble', ['message' => $message])
            @empty
                <div class="atende-empty-messages"><i class="bi bi-chat-dots"></i><span>Nenhuma mensagem salva.</span></div>
            @endforelse
        </div>

        <div id="chatFeedback" class="atende-chat-feedback" style="display:none;"></div>

        <form id="replyForm" method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.messages.store', $conversation) }}">
            @csrf
            <span class="visually-hidden">Digite <code>/</code> para inserir variáveis.</span>
            @php($workspaceQuickReplies = ($conversation->currentDepartment?->quickReplies ?? collect())->take(3))
            @if($workspaceQuickReplies->isNotEmpty() || $manualMessageTemplates->isNotEmpty())
                <div class="atende-quick-replies">
                    @foreach($workspaceQuickReplies as $reply)
                        <button type="button" data-quick-reply="{{ $reply->body }}">/{{ \Illuminate\Support\Str::slug($reply->title) }}</button>
                    @endforeach
                    @if($manualMessageTemplates->isNotEmpty())
                        <button id="replyTemplateButton" type="button" @disabled(! $canReply)>+ Respostas rapidas</button>
                    @endif
                </div>
            @else
                <button id="replyTemplateButton" type="button" class="d-none" disabled>Respostas rapidas</button>
            @endif
            <input type="hidden" id="replyTemplateId" name="message_template_id" value="">
            <input type="file" id="replyAttachment" name="attachment" accept="{{ $attachmentAccept }}" style="display:none;" @disabled(! $canReply)>
            <div class="atende-composer-wrap">
                <button type="button" class="atende-icon-button" aria-label="Emoji" title="Emoji"><i class="bi bi-emoji-smile"></i></button>
                <button id="replyAttachButton" type="button" class="atende-icon-button" aria-label="Anexar" title="Anexar" @disabled(! $canReply)><i class="bi bi-paperclip"></i></button>
                <div class="atende-composer-field">
                    <textarea id="replyBody" name="body" rows="1" placeholder="Digite uma mensagem" aria-label="Mensagem" @disabled(! $canReply)>{{ old('body') }}</textarea>
                    <div id="messageVariableMenu" class="atende-composer-menu" style="display:none;"></div>
                    <div id="manualTemplateMenu" class="atende-composer-menu" style="display:none;"></div>
                </div>
                <button id="replySubmitButton" type="submit" class="atende-send-button" aria-label="Enviar" title="Enviar" @disabled(! $canReply)><i class="bi bi-send-fill"></i></button>
            </div>
            <div id="replyTemplateInfo" class="atende-composer-info" style="display:none;">
                Template aplicado: <strong id="replyTemplateName"></strong>
                <button type="button" id="clearReplyTemplate">remover</button>
            </div>
            <div id="replyAttachmentInfo" class="atende-composer-info" style="display:none;">
                <i class="bi bi-paperclip"></i> <span id="replyAttachmentName"></span>
                <button type="button" id="clearReplyAttachment">remover</button>
            </div>
            @if(auth()->user()->hasFeature('payments') && $conversation->currentDepartment?->paymentMethodEnabled('pix'))
                <button id="quickChargeButton" type="button" class="d-none" @disabled(! $canReply)>Gerar PIX</button>
            @endif
            @if(auth()->user()->hasFeature('events') && $conversation->currentDepartment?->event_table_sales_enabled && $conversation->currentDepartment?->paymentMethodEnabled('pix'))
                <button id="eventSaleButton" type="button" class="d-none" @disabled(! $canReply)>Venda de evento</button>
            @endif
        </form>
    </section>

    @include($embeddedGrant ? 'embed.context' : 'conversations.partials.contact-sidebar')
</div>

@if($canEditContact)
@include('conversations.partials.contact-edit-modal')
@endif
@if($canTransfer)
@include('conversations.partials.transfer-modal')
@endif
@endsection

@push('scripts')
<script>
    const thread = document.getElementById('messageThread');
    if (thread) thread.scrollTop = thread.scrollHeight;

    const renderedMessages = thread ? Array.from(thread.querySelectorAll('[data-message-id]')) : [];
    let lastMessageId = Number(renderedMessages.at(-1)?.dataset.messageId || 0);
    const latestMessagesUrl = @json(\App\Support\ConversationRoutes::url('conversations.messages.latest', $conversation));
    const realtimeChannel = @json('organizations.'.$conversation->organization_id.'.conversations.'.$conversation->id);
    const statusBadge = document.getElementById('conversationStatusBadge');
    const replyForm = document.getElementById('replyForm');
    const replyBody = document.getElementById('replyBody');
    const replySubmitButton = document.getElementById('replySubmitButton');
    const replyAttachButton = document.getElementById('replyAttachButton');
    const replyAttachment = document.getElementById('replyAttachment');
    const replyAttachmentInfo = document.getElementById('replyAttachmentInfo');
    const replyAttachmentName = document.getElementById('replyAttachmentName');
    const clearReplyAttachment = document.getElementById('clearReplyAttachment');
    const chatFeedback = document.getElementById('chatFeedback');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    const messageVariableMenu = document.getElementById('messageVariableMenu');
    const manualTemplateMenu = document.getElementById('manualTemplateMenu');
    const messageVariables = @json($messageVariables);
    const manualMessageTemplates = @json($manualMessageTemplates);
    const replyTemplateButton = document.getElementById('replyTemplateButton');
    const replyTemplateId = document.getElementById('replyTemplateId');
    const replyTemplateInfo = document.getElementById('replyTemplateInfo');
    const replyTemplateName = document.getElementById('replyTemplateName');
    const clearReplyTemplate = document.getElementById('clearReplyTemplate');
    const quickChargeButton = document.getElementById('quickChargeButton');
    const eventSaleButton = document.getElementById('eventSaleButton');
    const attachmentStoreUrl = @json(\App\Support\ConversationRoutes::url('conversations.attachments.store', $conversation));
    let activeVariableIndex = 0;
    let filteredVariables = [];
    let currentVariableMatch = null;

    document.querySelectorAll('[data-quick-reply]').forEach((button) => {
        button.addEventListener('click', function () {
            if (!replyBody) return;
            replyBody.value = this.dataset.quickReply || '';
            replyBody.focus();
            replyBody.setSelectionRange(replyBody.value.length, replyBody.value.length);
        });
    });

    function appendMessage(message) {
        if (!thread || !message?.id || thread.querySelector(`[data-message-id="${message.id}"]`)) return;

        thread.insertAdjacentHTML('beforeend', message.html);
        lastMessageId = Math.max(lastMessageId, Number(message.id));
        thread.scrollTop = thread.scrollHeight;
    }

    function replaceMessage(message) {
        if (!thread || !message?.id) return appendMessage(message);

        const current = thread.querySelector(`[data-message-id="${message.id}"]`);
        if (current) {
            current.outerHTML = message.html;
            return;
        }

        appendMessage(message);
    }

    function showChatFeedback(type, text) {
        if (!chatFeedback) return;

        chatFeedback.style.display = 'flex';
        chatFeedback.className = `alert-erpro ${type === 'error' ? 'alert-error-erpro' : 'alert-success-erpro'}`;
        chatFeedback.innerHTML = `<i class="bi ${type === 'error' ? 'bi-exclamation-circle-fill' : 'bi-check-circle-fill'}"></i> ${escapeHtml(text)}`;

        window.setTimeout(() => {
            chatFeedback.style.display = 'none';
        }, 4500);
    }

    async function fetchLatestMessages() {
        if (!thread || document.hidden || window.etecEmbedEnded) return;

        try {
            const watchIds = Array.from(thread.querySelectorAll('[data-message-status="pending"], [data-message-status="sending"], [data-message-status="sent"], [data-message-status="failed"]'))
                .map((element) => element.dataset.messageId)
                .filter(Boolean)
                .slice(0, 50);
            const url = new URL(latestMessagesUrl, window.location.origin);
            url.searchParams.set('after_id', lastMessageId);
            if (watchIds.length) {
                url.searchParams.set('watch_ids', watchIds.join(','));
            }

            const response = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            window.checkEmbeddedAccess?.(response);
            if (!response.ok) return;

            const data = await response.json();

            if (data.messages?.length) {
                data.messages.forEach(appendMessage);
                lastMessageId = Math.max(lastMessageId, Number(data.last_message_id || 0));
            }

            if (data.watched_messages?.length) {
                data.watched_messages.forEach((message) => {
                    const current = thread.querySelector(`[data-message-id="${message.id}"]`);
                    if (current && (
                        current.dataset.messageStatus !== message.status
                        || current.dataset.messageUpdatedAt !== message.updated_at
                    )) {
                        replaceMessage(message);
                    }
                });
            }

            if (statusBadge && data.conversation?.status) {
                statusBadge.textContent = window.erproLabels?.conversationStatuses?.[data.conversation.status] || data.conversation.status;
            }
        } catch (error) {
            console.debug('Não foi possível atualizar mensagens agora.', error);
        }
    }

    let realtimeFallbackTimer = null;

    function startRealtimeFallback() {
        if (realtimeFallbackTimer) return;
        realtimeFallbackTimer = window.setInterval(fetchLatestMessages, 30000);
    }

    function stopRealtimeFallback() {
        if (!realtimeFallbackTimer) return;
        window.clearInterval(realtimeFallbackTimer);
        realtimeFallbackTimer = null;
    }

    let conversationRealtimeInitialized = false;

    function initializeConversationRealtime() {
        if (conversationRealtimeInitialized || !window.Echo || window.etecEmbedEnded) return;
        conversationRealtimeInitialized = true;

        window.Echo.private(realtimeChannel)
            .listen('.conversation.changed', () => fetchLatestMessages());

        const websocket = window.Echo.connector?.pusher?.connection;
        websocket?.bind('connected', () => {
            stopRealtimeFallback();
            fetchLatestMessages();
        });
        websocket?.bind('disconnected', startRealtimeFallback);
        websocket?.bind('unavailable', startRealtimeFallback);
    }

    startRealtimeFallback();
    initializeConversationRealtime();
    window.addEventListener('felitalk:realtime-ready', initializeConversationRealtime, { once: true });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) fetchLatestMessages();
    });

    function escapeHtml(value) {
        return String(value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    function getVariableMatch() {
        if (!replyBody) return null;

        const cursor = replyBody.selectionStart ?? replyBody.value.length;
        const beforeCursor = replyBody.value.slice(0, cursor);
        const match = beforeCursor.match(/(?:^|\s)\/([a-z0-9_]*)$/i);

        if (!match) return null;

        return {
            query: (match[1] || '').toLowerCase(),
            start: cursor - match[0].length + match[0].lastIndexOf('/'),
            end: cursor,
        };
    }

    function closeVariableMenu() {
        currentVariableMatch = null;
        filteredVariables = [];
        activeVariableIndex = 0;

        if (messageVariableMenu) {
            messageVariableMenu.style.display = 'none';
            messageVariableMenu.innerHTML = '';
        }
    }

    function closeTemplateMenu() {
        if (manualTemplateMenu) {
            manualTemplateMenu.style.display = 'none';
            manualTemplateMenu.innerHTML = '';
        }
    }

    function renderTemplateMenu() {
        if (!manualTemplateMenu || !manualMessageTemplates.length) return;

        const groups = manualMessageTemplates.reduce((acc, item) => {
            const category = item.category || 'Geral';
            acc[category] = acc[category] || [];
            acc[category].push(item);
            return acc;
        }, {});

        manualTemplateMenu.innerHTML = Object.entries(groups).map(([category, items]) => `
            <div style="padding:6px 4px 4px;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#64748b;">${escapeHtml(category)}</div>
            ${items.map((item) => `
                <button
                    type="button"
                    data-template-id="${item.id}"
                    style="width:100%;text-align:left;border:0;background:transparent;padding:10px 12px;border-radius:10px;margin-bottom:4px;"
                >
                    <strong style="display:block;font-size:13px;color:#111827;">${escapeHtml(item.name)}</strong>
                    <span style="display:block;font-size:12px;color:#6b7280;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escapeHtml(item.body)}</span>
                </button>
            `).join('')}
        `).join('');

        manualTemplateMenu.style.display = 'block';
    }

    function applyManualTemplate(templateId) {
        const selected = manualMessageTemplates.find((item) => Number(item.id) === Number(templateId));
        if (!selected || !replyBody) return;

        replyBody.value = selected.body;
        replyBody.focus();
        replyBody.setSelectionRange(replyBody.value.length, replyBody.value.length);

        if (replyTemplateId) replyTemplateId.value = selected.id;
        if (replyTemplateName) replyTemplateName.textContent = selected.name;
        if (replyTemplateInfo) replyTemplateInfo.style.display = 'block';

        closeTemplateMenu();
        closeVariableMenu();
    }

    function clearManualTemplateLink() {
        if (replyTemplateId) replyTemplateId.value = '';
        if (replyTemplateName) replyTemplateName.textContent = '';
        if (replyTemplateInfo) replyTemplateInfo.style.display = 'none';
    }

    function renderVariableMenu() {
        if (!messageVariableMenu || !filteredVariables.length) {
            closeVariableMenu();
            return;
        }

        messageVariableMenu.innerHTML = filteredVariables.map((item, index) => `
            <button
                type="button"
                data-variable-index="${index}"
                style="width:100%;text-align:left;border:0;background:${index === activeVariableIndex ? '#eff6ff' : 'transparent'};padding:10px 12px;border-radius:10px;display:flex;justify-content:space-between;gap:12px;align-items:flex-start;"
            >
                <span>
                    <strong style="display:block;font-size:13px;color:#111827;">/${escapeHtml(item.alias)}</strong>
                    <span style="display:block;font-size:12px;color:#6b7280;">${escapeHtml(item.label)}</span>
                </span>
                <span style="font-size:12px;color:#2563eb;max-width:54%;text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escapeHtml(item.value || item.token)}</span>
            </button>
        `).join('');

        messageVariableMenu.style.display = 'block';
    }

    function refreshVariableMenu() {
        currentVariableMatch = getVariableMatch();

        if (!currentVariableMatch) {
            closeVariableMenu();
            return;
        }

        filteredVariables = messageVariables.filter((item) => {
            if (!currentVariableMatch.query) return true;

            return item.alias.toLowerCase().includes(currentVariableMatch.query)
                || item.label.toLowerCase().includes(currentVariableMatch.query);
        });

        activeVariableIndex = 0;
        renderVariableMenu();
    }

    function applyVariable(index) {
        if (!replyBody || !currentVariableMatch || !filteredVariables[index]) return;

        const selected = filteredVariables[index];
        const value = replyBody.value;
        const replacement = selected.token;
        const nextValue = value.slice(0, currentVariableMatch.start) + replacement + value.slice(currentVariableMatch.end);
        const nextCursor = currentVariableMatch.start + replacement.length;

        replyBody.value = nextValue;
        replyBody.focus();
        replyBody.setSelectionRange(nextCursor, nextCursor);
        closeVariableMenu();
    }

    if (replyBody && replyForm) {
        replyBody.addEventListener('keydown', function (event) {
            if (messageVariableMenu?.style.display !== 'none' && filteredVariables.length) {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    activeVariableIndex = (activeVariableIndex + 1) % filteredVariables.length;
                    renderVariableMenu();
                    return;
                }

                if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    activeVariableIndex = (activeVariableIndex - 1 + filteredVariables.length) % filteredVariables.length;
                    renderVariableMenu();
                    return;
                }

                if (event.key === 'Enter' || event.key === 'Tab') {
                    event.preventDefault();
                    applyVariable(activeVariableIndex);
                    return;
                }

                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeVariableMenu();
                    return;
                }
            }

            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();

                if (replyBody.value.trim() !== '') {
                    replyForm.requestSubmit();
                }
            }
        });

        replyBody.addEventListener('input', refreshVariableMenu);
        replyBody.addEventListener('click', refreshVariableMenu);
        replyBody.addEventListener('keyup', function (event) {
            if (!['ArrowUp', 'ArrowDown', 'Enter', 'Tab', 'Escape'].includes(event.key)) {
                refreshVariableMenu();
            }
        });
        replyBody.addEventListener('blur', function () {
            window.setTimeout(closeVariableMenu, 120);
        });

        replyForm.addEventListener('submit', async function (event) {
            event.preventDefault();

            const body = replyBody.value.trim();
            const hasAttachment = Boolean(replyAttachment?.files?.length);

            if (!body && !hasAttachment) return;

            const originalBody = replyBody.value;
            const originalTemplateId = replyTemplateId?.value || '';
            const originalTemplateName = replyTemplateName?.textContent || '';
            const originalAttachmentFiles = replyAttachment?.files;
            const originalAttachmentFile = originalAttachmentFiles?.[0] || null;

            replyBody.value = '';
            clearManualTemplateLink();
            if (replyAttachment) {
                replyAttachment.value = '';
            }
            toggleReplyAttachmentInfo();
            closeVariableMenu();
            closeTemplateMenu();
            showChatFeedback('success', hasAttachment ? 'Anexo encaminhado para envio. A conversa será atualizada automaticamente.' : 'Mensagem encaminhada para envio. A conversa será atualizada automaticamente.');
            replySubmitButton?.setAttribute('disabled', 'disabled');
            replyAttachButton?.setAttribute('disabled', 'disabled');

            try {
                let response;

                if (hasAttachment) {
                    const formData = new FormData();
                    formData.append('body', originalBody);
                    formData.append('attachment', originalAttachmentFile);
                    if (originalTemplateId) {
                        formData.append('message_template_id', originalTemplateId);
                    }

                    response = await fetch(attachmentStoreUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: formData,
                    });
                } else {
                    response = await fetch(replyForm.action, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({
                            body,
                            message_template_id: originalTemplateId || null,
                        }),
                    });
                }

                window.checkEmbeddedAccess?.(response);
                const data = await response.json();

                if (data.message) {
                    replaceMessage(data.message);
                }

                if (statusBadge && data.conversation?.status) {
                    statusBadge.textContent = window.erproLabels?.conversationStatuses?.[data.conversation.status] || data.conversation.status;
                }

                if (response.ok && data.success) {
                    showChatFeedback('success', data.feedback || 'Mensagem enviada.');
                } else {
                    if (!data.message) {
                        replyBody.value = originalBody;
                        if (replyTemplateId) replyTemplateId.value = originalTemplateId;
                        if (replyTemplateName) replyTemplateName.textContent = originalTemplateName;
                        if (replyTemplateInfo) replyTemplateInfo.style.display = originalTemplateId ? 'block' : 'none';
                    }
                    showChatFeedback('error', data.feedback || 'Não foi possível enviar a mensagem.');
                }
            } catch (error) {
                replyBody.value = originalBody;
                if (replyTemplateId) replyTemplateId.value = originalTemplateId;
                if (replyTemplateName) replyTemplateName.textContent = originalTemplateName;
                if (replyTemplateInfo) replyTemplateInfo.style.display = originalTemplateId ? 'block' : 'none';
                showChatFeedback('error', 'Não foi possível enviar a mensagem agora.');
            } finally {
                replySubmitButton?.removeAttribute('disabled');
                replyAttachButton?.removeAttribute('disabled');
                replyBody.focus();
            }
        });
    }

    function toggleReplyAttachmentInfo() {
        if (!replyAttachmentInfo || !replyAttachmentName || !replyAttachment) return;

        const file = replyAttachment.files?.[0];

        if (!file) {
            replyAttachmentInfo.style.display = 'none';
            replyAttachmentName.textContent = '';
            return;
        }

        replyAttachmentInfo.style.display = 'block';
        replyAttachmentName.textContent = `${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`;
    }

    replyAttachButton?.addEventListener('click', function () {
        replyAttachment?.click();
    });

    replyAttachment?.addEventListener('change', toggleReplyAttachmentInfo);

    clearReplyAttachment?.addEventListener('click', function () {
        if (!replyAttachment) return;

        replyAttachment.value = '';
        toggleReplyAttachmentInfo();
    });

    if (messageVariableMenu) {
        messageVariableMenu.addEventListener('mousedown', function (event) {
            event.preventDefault();
            const button = event.target.closest('[data-variable-index]');
            if (!button) return;

            applyVariable(Number(button.dataset.variableIndex || 0));
        });
    }

    replyTemplateButton?.addEventListener('click', function () {
        if (!manualTemplateMenu) return;

        if (manualTemplateMenu.style.display === 'block') {
            closeTemplateMenu();
            return;
        }

        closeVariableMenu();
        renderTemplateMenu();
    });

    manualTemplateMenu?.addEventListener('mousedown', function (event) {
        event.preventDefault();
        const button = event.target.closest('[data-template-id]');
        if (!button) return;

        applyManualTemplate(button.dataset.templateId);
    });

    clearReplyTemplate?.addEventListener('click', function () {
        clearManualTemplateLink();
    });

    quickChargeButton?.addEventListener('click', async function () {
        quickChargeButton.setAttribute('disabled', 'disabled');
        replySubmitButton?.setAttribute('disabled', 'disabled');
        replyAttachButton?.setAttribute('disabled', 'disabled');

        try {
            const response = await fetch(replyForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    body: '/cobrar',
                    message_template_id: null,
                }),
            });
            const data = await response.json();

            if (data.message) {
                replaceMessage(data.message);
            }

            if (statusBadge && data.conversation?.status) {
                statusBadge.textContent = window.erproLabels?.conversationStatuses?.[data.conversation.status] || data.conversation.status;
            }

            showChatFeedback(response.ok && data.success ? 'success' : 'error', data.feedback || 'Comando de cobranca processado.');
        } catch (error) {
            showChatFeedback('error', 'Nao foi possivel iniciar a cobranca agora.');
        } finally {
            quickChargeButton.removeAttribute('disabled');
            replySubmitButton?.removeAttribute('disabled');
            replyAttachButton?.removeAttribute('disabled');
            replyBody?.focus();
        }
    });

    eventSaleButton?.addEventListener('click', async function () {
        eventSaleButton.setAttribute('disabled', 'disabled');
        try {
            const response = await fetch(replyForm.action, {
                method: 'POST',
                headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrfToken,'X-Requested-With':'XMLHttpRequest'},
                body: JSON.stringify({body:'/vendermesas', message_template_id:null}),
            });
            const data = await response.json();
            if (data.message) replaceMessage(data.message);
            showChatFeedback(response.ok && data.success ? 'success' : 'error', data.feedback || 'Comando de venda de evento processado.');
        } catch (error) {
            showChatFeedback('error', 'Nao foi possivel iniciar a venda de evento agora.');
        } finally {
            eventSaleButton.removeAttribute('disabled');
            replyBody?.focus();
        }
    });

    async function copyPixCode(text) {
        const value = (text || '').trim();

        if (!value) {
            showChatFeedback('error', 'Nao foi possivel localizar o codigo PIX.');
            return;
        }

        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(value);
            showChatFeedback('success', 'Codigo PIX copiado.');
            return;
        }

        const helper = document.createElement('textarea');
        helper.value = value;
        helper.setAttribute('readonly', 'readonly');
        helper.style.position = 'fixed';
        helper.style.opacity = '0';
        helper.style.pointerEvents = 'none';
        document.body.appendChild(helper);
        helper.focus();
        helper.select();
        document.execCommand('copy');
        document.body.removeChild(helper);
        showChatFeedback('success', 'Codigo PIX copiado.');
    }

    if (thread) {
        thread.addEventListener('click', async function (event) {
            const button = event.target.closest('[data-copy-pix]');
            if (!button) return;

            event.preventDefault();

            try {
                await copyPixCode(button.dataset.copyText || '');
            } catch (error) {
                showChatFeedback('error', 'Nao foi possivel copiar o codigo PIX agora.');
            }
        });

        thread.addEventListener('submit', async function (event) {
            const form = event.target.closest('.message-retry-form');
            if (!form) return;

            event.preventDefault();

            const button = form.querySelector('button[type="submit"]');
            button?.setAttribute('disabled', 'disabled');

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({}),
                });
                const data = await response.json();

                if (data.message) {
                    replaceMessage(data.message);
                }

                showChatFeedback(response.ok && data.success ? 'success' : 'error', data.feedback || 'Reenvio processado.');
            } catch (error) {
                showChatFeedback('error', 'Não foi possível reenviar a mensagem agora.');
            } finally {
                button?.removeAttribute('disabled');
            }
        });
    }

    const transferModal = document.getElementById('transferModal');
    if (transferModal) {
        transferModal.addEventListener('show.bs.modal', function (event) {
            const tab = event.relatedTarget?.dataset.transferTab || 'department';
            const target = tab === 'user' ? '#userTransferTab' : '#departmentTransferTab';
            const trigger = transferModal.querySelector(`[data-bs-target="${target}"]`);

            if (trigger && window.bootstrap) {
                window.bootstrap.Tab.getOrCreateInstance(trigger).show();
            }
        });
    }

    const conversationContactStudentIds = document.getElementById('conversationContactStudentIds');
    if (conversationContactStudentIds) {
        conversationContactStudentIds.addEventListener('change', function () {
            const selectedOptions = Array.from(this.selectedOptions);
            if (selectedOptions.length !== 1) return;

            const option = selectedOptions[0];
            const mappings = [
                ['conversationContactName', 'prefillName'],
                ['conversationContactPhone', 'prefillPhone'],
                ['conversationContactEmail', 'prefillEmail'],
                ['conversationContactDocument', 'prefillDocument'],
                ['conversationContactRelationship', 'prefillRelationship'],
                ['conversationContactNotes', 'prefillNotes'],
            ];

            mappings.forEach(([fieldId, datasetKey]) => {
                const field = document.getElementById(fieldId);
                const value = option.dataset[datasetKey] || '';

                if (field && field.value.trim() === '' && value.trim() !== '') {
                    field.value = value;
                }
            });

            const typeField = document.getElementById('conversationContactType');
            const suggestedType = option.dataset.prefillType || 'student';
            if (typeField && ['unknown', 'candidate', 'prospect'].includes(typeField.value) && suggestedType !== '') {
                typeField.value = suggestedType;
            }
        });
    }

    @if($errors->hasAny(['name', 'phone', 'email', 'document', 'contact_type', 'relationship', 'notes', 'student_ids', 'classroom_ids', 'tag_ids', 'new_students', 'new_classrooms', 'new_tags']))
    const contactEditModal = document.getElementById('contactEditModal');
    if (contactEditModal && window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(contactEditModal).show();
    }
    @endif
</script>
@endpush
