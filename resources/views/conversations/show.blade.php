@extends(($embeddedGrant ?? null) ? 'layouts.embedded' : 'layouts.painel')
@section('title', 'Atendimento')
@section('body-class', 'conversation-workspace')

@section('content')
@php
    $contactInitials = collect(preg_split('/\s+/', trim($displayName)))
        ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
@endphp

<div class="atende-workspace">
    <span class="visually-hidden">Visibilidade do histórico do atendimento</span>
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
            @if(! $embeddedGrant)
            <a href="{{ route('conversations.index') }}" class="atende-icon-button atende-mobile-only" aria-label="Voltar para conversas"><i class="bi bi-arrow-left"></i></a>
            @endif
            <span class="atende-avatar tone-2">{{ $contactInitials ?: 'C' }}</span>
            <div class="atende-chat-heading">
                <strong>{{ $displayName }}</strong>
                <span id="conversationAssignmentLabel">{{ $conversation->assignedUser?->name ? 'Responsavel: ' . $conversation->assignedUser->name : 'Aguardando responsavel' }} · {{ $conversation->currentDepartment?->name }}</span>
            </div>
            <span id="conversationStatusBadge" class="atende-sla" data-status-code="{{ $conversation->status }}">{{ $conversation->status === 'waiting' ? 'Aguardando' : \App\Models\Conversation::statusLabel($conversation->status) }}</span>
            @if($canFollow)
            <button type="button" id="conversationFollowButton" class="atende-icon-button {{ $conversationFollow ? 'is-active' : '' }}"
                data-followed="{{ $conversationFollow ? '1' : '0' }}"
                data-store-url="{{ route('conversations.follow.store', $conversation) }}"
                data-destroy-url="{{ route('conversations.follow.destroy', $conversation) }}"
                aria-label="{{ $conversationFollow ? 'Remover dos acompanhamentos' : 'Acompanhar conversa' }}"
                title="{{ $conversationFollow ? 'Remover dos acompanhamentos' : 'Acompanhar conversa' }}"><i class="bi {{ $conversationFollow ? 'bi-star-fill' : 'bi-star' }}"></i></button>
            @endif
            @if($schedulingEnabled)
            <button type="button" class="btn-outline-erpro ft-scheduling-header-action" data-bs-toggle="offcanvas" data-bs-target="#schedulingDrawer" aria-controls="schedulingDrawer"><i class="bi bi-calendar-plus"></i> <span>Agendar</span></button>
            @endif
            @unless($embeddedGrant)
            <button type="button" class="atende-icon-button" data-bs-toggle="modal" data-bs-target="#conversationAttachmentsModal" aria-label="Anexos da conversa" title="Anexos da conversa"><i class="bi bi-paperclip"></i></button>
            @endunless
            @unless($embeddedGrant)
                @include('layouts.partials.notifications-menu')
            @endunless
            @if(! $embeddedGrant)
            <button type="button" id="mobileContextToggle" class="atende-icon-button atende-mobile-only" aria-label="Abrir contexto" aria-expanded="false"><i class="bi bi-person-lines-fill"></i></button>
            @else
            <button type="button" class="atende-icon-button" id="embedContextToggle" aria-label="Contexto do cliente" aria-expanded="false"><i class="bi bi-person-lines-fill"></i></button>
            @endif
            @if($canTransfer)
            <button type="button" class="atende-icon-button" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="department" aria-label="Mais acoes" title="Mais acoes"><i class="bi bi-three-dots"></i></button>
            @endif
        </header>

        @if($canFollow)
        <div id="conversationFollowNotice" class="atende-follow-notice" @if(! $conversationFollow) hidden @endif>
            <i class="bi bi-star-fill"></i>
            <span>{{ $conversationFollow?->conversation_message_id ? 'Você está acompanhando uma mensagem desta conversa.' : 'Você está acompanhando esta conversa.' }}</span>
            <a href="{{ route('conversations.index', ['filter' => 'followed']) }}">Ver acompanhamentos</a>
        </div>
        @endif

        <div class="message-thread" id="messageThread">
            @if($visibleMessages->count() >= 50)
                <button type="button" id="loadOlderMessages" class="atende-load-older">Carregar mensagens anteriores</button>
            @endif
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

        <button type="button" id="newMessagesIndicator" class="atende-new-messages" hidden>↓ <span>0</span> novas mensagens</button>
        <div id="connectionNotice" class="atende-connection-notice" role="status" aria-live="polite" hidden>Conexão instável. Tentando sincronizar.</div>

        <div id="chatFeedback" class="atende-chat-feedback" style="display:none;"></div>

        @if($meetingsEnabled && $canReply && ! $isInternalPortal)
            <div class="ft-meeting-actions">
                <form method="POST" action="{{ route('conversations.meetings.store', $conversation) }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <button type="submit" class="btn-outline-erpro"><i class="bi bi-camera-video"></i> Iniciar videochamada</button>
                </form>
            </div>
        @endif
        @if($meetingsEnabled && $conversationMeetings->isNotEmpty())
            <section class="ft-meetings" aria-label="Videochamadas desta conversa">
                @foreach($conversationMeetings as $meeting)
                    <div class="ft-meeting-card">
                        <strong>Videochamada #{{ $meeting->id }}</strong>
                        <span>{{ ['creating' => 'Criando', 'waiting' => 'Aguardando', 'active' => 'Em andamento', 'ended' => 'Encerrada', 'cancelled' => 'Cancelada', 'failed' => 'Falhou'][$meeting->status] ?? $meeting->status }}</span>
                        <span>{{ $displayName }} · {{ $meeting->created_at?->format('d/m H:i') }}</span>
                        @if($meeting->host_url && in_array(parse_url($meeting->host_url, PHP_URL_SCHEME), ['https'], true))
                            <a href="{{ $meeting->host_url }}" target="_blank" rel="noopener noreferrer">Entrar</a>
                        @endif
                        @if($canReply && $meeting->guest_url && in_array($meeting->status, ['waiting', 'active'], true))
                            <form method="POST" action="{{ route('conversations.meetings.invite', [$conversation, $meeting]) }}">@csrf<button type="submit">Reenviar convite</button></form>
                        @endif
                        @if($canReply && $meeting->remote_meeting_id && in_array($meeting->status, ['creating', 'waiting', 'active'], true))
                            <form method="POST" action="{{ route('conversations.meetings.refresh', [$conversation, $meeting]) }}">@csrf<button type="submit">Atualizar estado</button></form>
                        @endif
                        @if($canReply && in_array($meeting->status, ['waiting', 'active'], true))
                            <form method="POST" action="{{ route('conversations.meetings.end', [$conversation, $meeting]) }}">@csrf<button type="submit">Encerrar</button></form>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif
        @if($errors->has('meeting'))<p class="ft-meeting-error" role="alert">{{ $errors->first('meeting') }}</p>@endif

        <form id="replyForm" method="POST" action="{{ \App\Support\ConversationRoutes::url('conversations.messages.store', $conversation) }}">
            @csrf
            <label class="visually-hidden" for="replyBody">Mensagem para {{ $displayName }}. Digite / para inserir variáveis.</label>
            <div class="atende-composer-recipient" aria-live="polite">{{ $conversation->whatsappInstance?->name ?? 'Canal de atendimento' }} · {{ $displayName }}</div>
            <input type="hidden" id="replyToMessageId" name="reply_to_message_id" value="">
            <div id="replyContextInfo" class="atende-reply-context" style="display:none;" aria-live="polite">
                <div>
                    <strong id="replyContextLabel"></strong>
                    <span id="replyContextPreview"></span>
                </div>
                <button type="button" id="clearReplyContext" aria-label="Cancelar resposta à mensagem"><i class="bi bi-x-lg"></i></button>
            </div>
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
            @if(app(\App\Services\Storage\TemporaryAttachmentLinkService::class)->supports($conversation->whatsappInstance))
                <div class="small text-muted">
                    {{ $conversation->whatsappInstance->isCloudApiProvider() ? 'Documentos não aceitos pela Meta' : 'Arquivos XML e JSON' }} serão enviados por link temporário de 24h. Use somente para arquivos autorizados para compartilhamento externo.
                </div>
            @endif
            <input type="file" id="replyAttachment" name="attachments[]" accept="{{ $attachmentAccept }}" multiple style="display:none;" @disabled(! $canReply)>
            <div class="atende-composer-wrap">
                <button type="button" class="atende-icon-button" aria-label="Emoji" title="Emoji"><i class="bi bi-emoji-smile"></i></button>
                <button id="replyAttachButton" type="button" class="atende-icon-button" aria-label="Anexar" title="Anexar" @disabled(! $canReply)><i class="bi bi-paperclip"></i></button>
                <div class="atende-composer-field">
                    <textarea id="replyBody" name="body" rows="1" placeholder="Digite uma mensagem" @disabled(! $canReply)>{{ old('body') }}</textarea>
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
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                    <span><i class="bi bi-paperclip"></i> Arquivos selecionados</span>
                    <button type="button" id="clearReplyAttachment">remover todos</button>
                </div>
                <ol id="replyAttachmentName" style="margin:6px 0 0;padding-left:22px;"></ol>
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
@unless($embeddedGrant)
@include('conversations.partials.attachments-modal')
@if($schedulingEnabled)
@include('conversations.partials.scheduling-drawer')
@endif
@endunless
@endsection

@push('scripts')
@unless($embeddedGrant ?? null)
@include('conversations.partials.sync-script')
@endunless
<script>
    const thread = document.getElementById('messageThread');
    if (thread) {
        thread.scrollTop = thread.scrollHeight;
        const focusedMessageId = @json(request()->integer('message_id'));
        if (focusedMessageId) {
            const focusedMessage = thread.querySelector(`[data-message-id="${focusedMessageId}"]`);
            focusedMessage?.scrollIntoView({ block: 'center' });
            focusedMessage?.classList.add('is-reply-target');
            if (focusedMessage) window.setTimeout(() => focusedMessage.classList.remove('is-reply-target'), 1800);
        }
    }

    const renderedMessages = thread ? Array.from(thread.querySelectorAll('[data-message-id]')) : [];
    let lastMessageId = Number(renderedMessages.at(-1)?.dataset.messageId || 0);
    const latestMessagesUrl = @json(\App\Support\ConversationRoutes::url('conversations.messages.latest', $conversation));
    const historyMessagesUrl = @json(route('conversations.messages.history', $conversation));
    const statusBadge = document.getElementById('conversationStatusBadge');
    const assignmentLabel = document.getElementById('conversationAssignmentLabel');
    const replyForm = document.getElementById('replyForm');
    document.querySelectorAll('.ft-meeting-actions form, .ft-meeting-card form').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.submitted === 'true') { event.preventDefault(); return; }
            form.dataset.submitted = 'true';
            form.setAttribute('aria-busy', 'true');
            const button = form.querySelector('button[type="submit"]');
            if (button) { button.disabled = true; button.classList.add('is-loading'); }
        });
    });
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
    const replyToMessageId = document.getElementById('replyToMessageId');
    const replyContextInfo = document.getElementById('replyContextInfo');
    const replyContextLabel = document.getElementById('replyContextLabel');
    const replyContextPreview = document.getElementById('replyContextPreview');
    const clearReplyContext = document.getElementById('clearReplyContext');
    const quickChargeButton = document.getElementById('quickChargeButton');
    const eventSaleButton = document.getElementById('eventSaleButton');
    const replyAvailability = window.FeliTalkSync.replyControls(@json((bool) $canReply), [replyBody], [
        replySubmitButton, replyAttachButton, replyAttachment, quickChargeButton, eventSaleButton,
        @if($manualMessageTemplates->isNotEmpty()) replyTemplateButton, @endif
        ...document.querySelectorAll('[data-quick-reply]'),
    ]);
    const lifecycleAvailability = window.FeliTalkSync.lifecycleControls({
        status: @json($conversation->status), can_close: @json((bool) $canClose), can_reopen: @json((bool) $canReopen),
    }, [...document.querySelectorAll('[data-conversation-action]')],
    document.querySelector('[data-conversation-more-actions]'), statusBadge);
    const attachmentStoreUrl = @json(\App\Support\ConversationRoutes::url('conversations.attachments.store', $conversation));
    const attachmentBatchMaxFiles = @json($attachmentBatchMaxFiles);
    const attachmentBatchMaxBytes = @json($attachmentBatchMaxBytes);
    let selectedAttachmentFiles = [];
    let activeVariableIndex = 0;
    let filteredVariables = [];
    let currentVariableMatch = null;
    let pendingNewMessages = 0;
    let syncInFlight = false;
    let syncQueued = false;
    let messageFullSync = false;
    let consecutiveSyncFailures = 0;
    let realtimeFallbackTimer = null;
    const activePollingDelay = 2000;
    const maximumPollingDelay = 15000;
    const newMessagesIndicator = document.getElementById('newMessagesIndicator');
    const connectionNotice = document.getElementById('connectionNotice');
    const loadOlderMessages = document.getElementById('loadOlderMessages');
    const mobileContextToggle = document.getElementById('mobileContextToggle');
    const mobileContextClose = document.getElementById('mobileContextClose');
    const contextPanel = document.getElementById('contactDetailsCard');
    const conversationFollowButton = document.getElementById('conversationFollowButton');
    const conversationFollowNotice = document.getElementById('conversationFollowNotice');

    function applyFollowState(followed, messageId = null) {
        if (!conversationFollowButton) return;
        conversationFollowButton.dataset.followed = followed ? '1' : '0';
        conversationFollowButton.classList.toggle('is-active', followed);
        const label = followed ? 'Remover dos acompanhamentos' : 'Acompanhar conversa';
        conversationFollowButton.setAttribute('aria-label', label);
        conversationFollowButton.title = label;
        conversationFollowButton.querySelector('i')?.classList.toggle('bi-star-fill', followed);
        conversationFollowButton.querySelector('i')?.classList.toggle('bi-star', !followed);
        if (conversationFollowNotice) {
            conversationFollowNotice.hidden = !followed;
            const noticeLabel = conversationFollowNotice.querySelector('span');
            if (noticeLabel) noticeLabel.textContent = messageId
                ? 'Você está acompanhando uma mensagem desta conversa.'
                : 'Você está acompanhando esta conversa.';
        }
        document.querySelector(`[data-conversation-id="{{ $conversation->id }}"]`)?.classList.toggle('is-followed', followed);
        thread?.querySelectorAll('[data-follow-message-id]').forEach((button) => {
            button.classList.toggle('is-active', followed && Number(button.dataset.followMessageId) === Number(messageId));
        });
    }

    async function updateFollow(messageId = null, remove = false) {
        const url = remove ? conversationFollowButton?.dataset.destroyUrl : conversationFollowButton?.dataset.storeUrl;
        if (!url) return;
        try {
            const response = await fetch(url, {
                method: remove ? 'DELETE' : 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: remove ? null : JSON.stringify({ message_id: messageId }),
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Não foi possível atualizar o acompanhamento.');
            applyFollowState(Boolean(data.followed), data.message_id);
            showChatFeedback('success', data.feedback);
        } catch (error) {
            showChatFeedback('error', error.message || 'Não foi possível atualizar o acompanhamento.');
        }
    }

    conversationFollowButton?.addEventListener('click', () => {
        updateFollow(null, conversationFollowButton.dataset.followed === '1');
    });

    function setReplyContext(messageId, label, preview) {
        if (!replyToMessageId || !replyContextInfo || !replyContextLabel || !replyContextPreview) return;
        replyToMessageId.value = String(messageId || '');
        replyContextLabel.textContent = label || 'Mensagem citada';
        replyContextPreview.textContent = preview || '[Mensagem]';
        replyContextInfo.style.display = 'flex';
        replyBody?.focus();
    }

    function clearMessageReplyContext() {
        if (replyToMessageId) replyToMessageId.value = '';
        if (replyContextLabel) replyContextLabel.textContent = '';
        if (replyContextPreview) replyContextPreview.textContent = '';
        if (replyContextInfo) replyContextInfo.style.display = 'none';
    }

    clearReplyContext?.addEventListener('click', clearMessageReplyContext);

    document.querySelectorAll('[data-quick-reply]').forEach((button) => {
        button.addEventListener('click', function () {
            if (!replyBody) return;
            replyBody.value = this.dataset.quickReply || '';
            replyBody.focus();
            replyBody.setSelectionRange(replyBody.value.length, replyBody.value.length);
        });
    });

    function isThreadNearBottom() {
        return !thread || thread.scrollHeight - thread.scrollTop - thread.clientHeight < 96;
    }

    function appendMessage(message, shouldScroll = true) {
        if (!thread || !message?.id || thread.querySelector(`[data-message-id="${message.id}"]`)) return;

        thread.querySelector('.atende-empty-messages')?.remove();
        thread.insertAdjacentHTML('beforeend', message.html);
        lastMessageId = Math.max(lastMessageId, Number(message.id));
        const inserted = thread.querySelector(`[data-message-id="${message.id}"]`);
        inserted?.classList.add('is-realtime-new');
        inserted?.addEventListener('animationend', () => inserted.classList.remove('is-realtime-new'), { once: true });
        if (shouldScroll) {
            thread.scrollTo({ top: thread.scrollHeight, behavior: 'smooth' });
        } else {
            pendingNewMessages += 1;
            if (newMessagesIndicator) {
                newMessagesIndicator.hidden = false;
                newMessagesIndicator.querySelector('span').textContent = pendingNewMessages;
            }
        }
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
        chatFeedback.className = `alert-erpro ${type === 'error' ? 'alert-error-erpro' : type === 'warning' ? 'alert-warning-erpro' : type === 'info' ? 'ft-alert-info' : 'alert-success-erpro'}`;
        chatFeedback.innerHTML = `<i class="bi ${type === 'error' ? 'bi-exclamation-circle-fill' : type === 'warning' ? 'bi-exclamation-triangle-fill' : type === 'info' ? 'bi-arrow-repeat' : 'bi-check-circle-fill'}"></i> ${escapeHtml(text)}`;

        window.clearTimeout(chatFeedback.hideTimer);
        if (type !== 'info') {
            chatFeedback.hideTimer = window.setTimeout(() => {
                chatFeedback.style.display = 'none';
            }, 4500);
        }
    }

    function pollingDelay() {
        if (!navigator.onLine) return maximumPollingDelay;

        return Math.min(activePollingDelay * Math.max(1, 2 ** consecutiveSyncFailures), maximumPollingDelay);
    }

    function scheduleMessagePolling(delay = pollingDelay()) {
        if (realtimeFallbackTimer) window.clearTimeout(realtimeFallbackTimer);
        realtimeFallbackTimer = window.setTimeout(fetchLatestMessages, delay);
    }

    function fetchLatestMessages() {
        if (!thread || document.hidden || !navigator.onLine || window.etecEmbedEnded) return;
        if (syncInFlight) {
            syncQueued = true;
            return;
        }
        syncInFlight = true;
        const shouldScroll = isThreadNearBottom();
        let failed = false;
        const requestedFullSync = messageFullSync;
        messageFullSync = false;

        const watchIds = Array.from(thread.querySelectorAll('[data-message-id]'))
            .map((element) => element.dataset.messageId)
            .filter(Boolean)
            .slice(-50);
        const url = new URL(latestMessagesUrl, window.location.origin);
        url.searchParams.set('after_id', lastMessageId);
        if (requestedFullSync) url.searchParams.set('full_sync', '1');
        if (watchIds.length) url.searchParams.set('watch_ids', watchIds.join(','));
        const watchVersions = {};
        watchIds.forEach(id => {
            const element = thread.querySelector(`[data-message-id="${id}"]`);
            watchVersions[id] = { updated_at: element.dataset.messageUpdatedAt, status: element.dataset.messageStatus };
        });
        url.searchParams.set('watch_versions', JSON.stringify(watchVersions));

        window.FeliTalkSync.ajax({
            url: url.toString(),
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 10000,
            headers: { 'Accept': 'application/json' },
        }).then((data) => {
            consecutiveSyncFailures = 0;
            if (connectionNotice) connectionNotice.hidden = true;

            if (data.messages?.length) {
                data.messages.forEach((message) => {
                    const current = thread.querySelector(`[data-message-id="${message.id}"]`);
                    if (current && data.full_sync) replaceMessage(message);
                    else appendMessage(message, shouldScroll);
                });
                lastMessageId = Math.max(lastMessageId, Number(data.last_message_id || 0));
            }
            if (data.has_more) syncQueued = true;
            replyAvailability.update(data.conversation);
            lifecycleAvailability.update(data.conversation);
            window.dispatchEvent(new CustomEvent('felitalk:conversation-state', { detail: data.conversation }));
            document.querySelectorAll('[data-sync-sla]').forEach(element => {
                const value = data.conversation?.[element.dataset.syncSla];
                element.textContent = value ? new Date(value).toLocaleString('pt-BR') : 'Não definido';
            });
            document.querySelectorAll('[data-sync-status]').forEach(element => {
                element.textContent = window.erproLabels?.conversationStatuses?.[data.conversation?.status] || data.conversation?.status || '';
            });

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
            if (assignmentLabel && data.conversation) {
                const owner = data.conversation.assigned_user_name
                    ? `Responsavel: ${data.conversation.assigned_user_name}`
                    : 'Aguardando responsavel';
                assignmentLabel.textContent = `${owner} · ${data.conversation.department_name || 'Triagem'}`;
            }
        }).catch((xhr, status, error) => {
            failed = true;
            if (requestedFullSync) messageFullSync = true;
            consecutiveSyncFailures = Math.min(4, consecutiveSyncFailures + 1);
            if (connectionNotice) connectionNotice.hidden = false;
            window.checkEmbeddedAccess?.(xhr);
            if ([401, 403].includes(xhr.status)) {
                replyAvailability.update({ can_reply: false });
                lifecycleAvailability.update({ can_close: false, can_reopen: false });
            }
            console.debug('Não foi possível atualizar mensagens agora.', status, error || xhr.status);
        }).always(() => {
            syncInFlight = false;
            if (!failed && syncQueued) {
                syncQueued = false;
                scheduleMessagePolling(0);
            } else {
                syncQueued = false;
                scheduleMessagePolling();
            }
        });
    }

    fetchLatestMessages();
    window.addEventListener('felitalk:full-sync', () => {
        messageFullSync = true;
        scheduleMessagePolling(0);
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            scheduleMessagePolling(0);
        } else if (realtimeFallbackTimer) {
            window.clearTimeout(realtimeFallbackTimer);
        }
    });
    window.addEventListener('online', () => {
        consecutiveSyncFailures = 0;
        scheduleMessagePolling(0);
    });

    function syncMobileViewport() {
        const height = window.visualViewport?.height || window.innerHeight;
        document.documentElement.style.setProperty('--felitalk-viewport-height', `${height}px`);
    }
    window.visualViewport?.addEventListener('resize', syncMobileViewport);
    window.visualViewport?.addEventListener('scroll', syncMobileViewport);
    syncMobileViewport();

    newMessagesIndicator?.addEventListener('click', () => {
        thread?.scrollTo({ top: thread.scrollHeight, behavior: 'smooth' });
        pendingNewMessages = 0;
        newMessagesIndicator.hidden = true;
    });

    thread?.addEventListener('scroll', () => {
        if (isThreadNearBottom() && newMessagesIndicator) {
            pendingNewMessages = 0;
            newMessagesIndicator.hidden = true;
        }
    }, { passive: true });

    loadOlderMessages?.addEventListener('click', async () => {
        const firstMessage = thread?.querySelector('[data-message-id]');
        if (!firstMessage) return;
        loadOlderMessages.disabled = true;
        const previousHeight = thread.scrollHeight;
        try {
            const url = new URL(historyMessagesUrl, window.location.origin);
            url.searchParams.set('before_id', firstMessage.dataset.messageId);
            const response = await fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error(`history:${response.status}`);
            const data = await response.json();
            const anchor = document.querySelector('.atende-day-divider');
            anchor?.insertAdjacentHTML('afterend', (data.messages || []).map((message) => message.html).join(''));
            thread.scrollTop += thread.scrollHeight - previousHeight;
            loadOlderMessages.hidden = !data.has_more;
        } catch (error) {
            showChatFeedback('error', 'Não foi possível carregar mensagens anteriores.');
        } finally {
            loadOlderMessages.disabled = false;
        }
    });

    mobileContextToggle?.addEventListener('click', () => {
        const open = contextPanel?.classList.toggle('is-mobile-open') || false;
        mobileContextToggle.setAttribute('aria-expanded', String(open));
    });
    mobileContextClose?.addEventListener('click', () => {
        contextPanel?.classList.remove('is-mobile-open');
        mobileContextToggle?.setAttribute('aria-expanded', 'false');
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
        const draftKey = `felitalk:conversation:${@json($conversation->id)}:draft`;
        let activeMessageIdempotencyKey = null;
        if (!replyBody.value) {
            try { replyBody.value = sessionStorage.getItem(draftKey) || ''; } catch (_) {}
        }
        replyBody.addEventListener('input', () => {
            try { sessionStorage.setItem(draftKey, replyBody.value); } catch (_) {}
        });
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
            const hasAttachment = selectedAttachmentFiles.length > 0;

            if (!body && !hasAttachment) return;
            if (!replyAvailability.begin()) return;

            const originalBody = replyBody.value;
            const originalTemplateId = replyTemplateId?.value || '';
            const originalTemplateName = replyTemplateName?.textContent || '';
            const originalAttachmentFiles = selectedAttachmentFiles.slice();
            const originalReplyToMessageId = replyToMessageId?.value || '';

            closeVariableMenu();
            closeTemplateMenu();
            showChatFeedback('info', hasAttachment ? 'Preparando envio…' : 'Enviando mensagem…');

            try {
                let response;
                activeMessageIdempotencyKey = activeMessageIdempotencyKey
                    || (window.crypto?.randomUUID?.() ?? `message-${Date.now()}-${Math.random().toString(16).slice(2)}`);

                if (hasAttachment) {
                    const formData = new FormData();
                    formData.append('body', originalBody);
                    formData.append('idempotency_key', activeMessageIdempotencyKey);
                    if (originalAttachmentFiles.length === 1) {
                        formData.append('attachment', originalAttachmentFiles[0]);
                    } else {
                        originalAttachmentFiles.forEach((file) => formData.append('attachments[]', file));
                    }
                    if (originalTemplateId) {
                        formData.append('message_template_id', originalTemplateId);
                    }
                    if (originalReplyToMessageId) {
                        formData.append('reply_to_message_id', originalReplyToMessageId);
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
                            reply_to_message_id: originalReplyToMessageId || null,
                            idempotency_key: activeMessageIdempotencyKey,
                        }),
                    });
                }

                window.checkEmbeddedAccess?.(response);
                const data = await response.json();
                activeMessageIdempotencyKey = null;

                if (Array.isArray(data.results)) {
                    data.results.forEach((result) => {
                        if (result.message) replaceMessage(result.message);
                    });
                } else if (data.message) {
                    replaceMessage(data.message);
                    clearMessageReplyContext();
                }

                if (statusBadge && data.conversation?.status) {
                    statusBadge.textContent = window.erproLabels?.conversationStatuses?.[data.conversation.status] || data.conversation.status;
                }

                if (Array.isArray(data.results)) {
                    const firstPersisted = data.results.some((result) => result.index === 0 && result.persisted);
                    selectedAttachmentFiles = data.results
                        .filter((result) => !result.persisted)
                        .map((result) => originalAttachmentFiles[result.index])
                        .filter(Boolean);
                    if (firstPersisted && replyBody.value === originalBody) {
                        replyBody.value = '';
                        try { sessionStorage.removeItem(draftKey); } catch (_) {}
                    }
                    if (firstPersisted) clearMessageReplyContext();
                    if (data.results.some((result) => result.persisted)) clearManualTemplateLink();
                    if (replyAttachment) replyAttachment.value = '';
                    toggleReplyAttachmentInfo();
                    showChatFeedback(data.success ? 'success' : (data.partial ? 'warning' : 'error'), data.feedback || 'Lote processado.');
                } else if (response.ok && data.success) {
                    if (replyBody.value === originalBody) {
                        replyBody.value = '';
                        try { sessionStorage.removeItem(draftKey); } catch (_) {}
                    }
                    clearManualTemplateLink();
                    clearMessageReplyContext();
                    selectedAttachmentFiles = [];
                    if (replyAttachment) replyAttachment.value = '';
                    toggleReplyAttachmentInfo();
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
                replyAvailability.end();
                replyBody.focus();
            }
        });
    }

    function toggleReplyAttachmentInfo() {
        if (!replyAttachmentInfo || !replyAttachmentName || !replyAttachment) return;

        if (selectedAttachmentFiles.length === 0) {
            replyAttachmentInfo.style.display = 'none';
            replyAttachmentName.replaceChildren();
            return;
        }

        replyAttachmentInfo.style.display = 'block';
        replyAttachmentName.replaceChildren(...selectedAttachmentFiles.map((file, index) => {
            const item = document.createElement('li');
            item.style.marginTop = '4px';
            item.textContent = `${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB) `;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.dataset.attachmentIndex = String(index);
            remove.textContent = 'remover';
            remove.setAttribute('aria-label', `Remover ${file.name}`);
            item.appendChild(remove);
            return item;
        }));
    }

    replyAttachButton?.addEventListener('click', function () {
        replyAttachment?.click();
    });

    replyAttachment?.addEventListener('change', function () {
        const additions = Array.from(replyAttachment.files || []);
        const combined = selectedAttachmentFiles.concat(additions);
        const totalBytes = combined.reduce((sum, file) => sum + file.size, 0);
        if (combined.length > attachmentBatchMaxFiles) {
            showChatFeedback('error', `Selecione no máximo ${attachmentBatchMaxFiles} arquivos por envio.`);
        } else if (totalBytes > attachmentBatchMaxBytes) {
            showChatFeedback('error', 'O tamanho total dos arquivos excede o limite do lote.');
        } else {
            selectedAttachmentFiles = combined;
        }
        replyAttachment.value = '';
        toggleReplyAttachmentInfo();
    });

    replyAttachmentName?.addEventListener('click', function (event) {
        const button = event.target.closest('[data-attachment-index]');
        if (!button) return;
        selectedAttachmentFiles.splice(Number(button.dataset.attachmentIndex), 1);
        toggleReplyAttachmentInfo();
    });

    clearReplyAttachment?.addEventListener('click', function () {
        if (!replyAttachment) return;

        selectedAttachmentFiles = [];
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
        if (!replyAvailability.begin()) return;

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
            replyAvailability.end();
            replyBody?.focus();
        }
    });

    eventSaleButton?.addEventListener('click', async function () {
        if (!replyAvailability.begin()) return;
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
            replyAvailability.end();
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
            const replyButton = event.target.closest('[data-reply-message-id]');
            if (replyButton) {
                event.preventDefault();
                setReplyContext(replyButton.dataset.replyMessageId, replyButton.dataset.replyLabel, replyButton.dataset.replyPreview);
                return;
            }

            const reference = event.target.closest('[data-scroll-to-message]');
            const followMessageButton = event.target.closest('[data-follow-message-id]');
            if (followMessageButton) {
                event.preventDefault();
                updateFollow(Number(followMessageButton.dataset.followMessageId));
                return;
            }
            if (reference) {
                event.preventDefault();
                const target = thread.querySelector(`[data-message-id="${reference.dataset.scrollToMessage}"]`);
                if (target) {
                    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    target.classList.add('is-reply-target');
                    window.setTimeout(() => target.classList.remove('is-reply-target'), 1400);
                } else {
                    const destination = new URL(window.location.href);
                    destination.searchParams.set('message_id', reference.dataset.scrollToMessage);
                    window.location.assign(destination.toString());
                }
                return;
            }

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
