@extends('layouts.painel')
@section('title', 'Atendimento')

@section('content')
<div class="page-header">
    <div>
        <h1>{{ $displayName }}</h1>
        <p>
            {{ $displaySubtitle }}
            @if($internalReferenceCode)
                - Código {{ $internalReferenceCode }}
            @endif
        </p>
    </div>
    <div class="conversation-actions">
        <a href="{{ route('conversations.index') }}" class="btn-outline-erpro">
            <i class="bi bi-arrow-left"></i> Voltar
        </a>
        @if($canAssign)
            <form method="POST"
                  action="{{ route('conversations.assign', $conversation) }}"
                  data-swal-confirm="true"
                  data-swal-icon="question"
                  data-swal-title="Assumir atendimento?"
                  data-swal-text="Você passará a ser o atendente responsável por esta conversa."
                  data-swal-confirm-button="Sim, assumir">
                @csrf
                <button type="submit" class="btn-primary-erpro">
                    <i class="bi bi-person-check"></i> Assumir atendimento
                </button>
            </form>
        @endif
        <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="department" @disabled(! $canTransfer)>
            <i class="bi bi-diagram-3"></i> Encaminhar departamento
        </button>
        <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#transferModal" data-transfer-tab="user" @disabled(! $canTransfer)>
            <i class="bi bi-person-arrows"></i> Transferir atendente
        </button>
        @if($conversation->status === 'closed')
            <form method="POST"
                  action="{{ route('conversations.reopen', $conversation) }}"
                  data-swal-confirm="true"
                  data-swal-icon="question"
                  data-swal-title="Reabrir atendimento?"
                  data-swal-text="A conversa voltará para a fila ativa e poderá receber novas mensagens."
                  data-swal-confirm-button="Sim, reabrir">
                @csrf
                <button type="submit" class="btn-outline-erpro" @disabled(! $canReopen)>
                    <i class="bi bi-arrow-counterclockwise"></i> Reabrir
                </button>
            </form>
        @else
            <form method="POST"
                  action="{{ route('conversations.close', $conversation) }}"
                  data-swal-confirm="true"
                  data-swal-icon="warning"
                  data-swal-title="Encerrar atendimento?"
                  data-swal-text="O atendimento será encerrado e o cliente precisará enviar nova mensagem para reabrir o fluxo."
                  data-swal-confirm-button="Sim, encerrar"
                  data-swal-confirm-color="#dc2626">
                @csrf
                <button type="submit" class="btn-outline-erpro" @disabled(! $canClose)>
                    <i class="bi bi-check2-circle"></i> Encerrar
                </button>
            </form>
        @endif
        @unless($isInternalPortal)
            <a href="#contactDetailsCard" class="btn-outline-erpro">
                <i class="bi bi-eye"></i> Ver cliente
            </a>
        @endunless
        @if($canEditContact)
            <button type="button" class="btn-outline-erpro" data-bs-toggle="modal" data-bs-target="#contactEditModal">
                <i class="bi bi-pencil-square"></i> Editar contato
            </button>
        @endif
    </div>
</div>

<div class="chat-shell">
    <aside class="erpro-card">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
            <strong style="font-size:13.5px;">Conversas abertas</strong>
            <a href="{{ route('conversations.index') }}" style="font-size:12px;text-decoration:none;">Ver todas</a>
        </div>
        <div class="conversation-mini-list">
            @forelse($conversations as $item)
                <a href="{{ route('conversations.show', $item) }}" class="conversation-mini-item {{ $item->id === $conversation->id ? 'active' : '' }}">
                    <div style="display:flex;justify-content:space-between;gap:8px;">
                        <strong style="font-size:13px;">{{ $item->origin === 'internal_portal' ? ($item->internalReferenceCode() . ' · ' . ($item->subject ?: 'Solicitação interna')) : ($item->contact?->name ?: $item->contact?->phone) }}</strong>
                        @if($item->unread_count)
                            <span class="badge-erpro badge-red">{{ $item->unread_count }}</span>
                        @endif
                    </div>
                    <div style="font-size:12px;color:#6b7280;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                        {{ $item->last_message ?: 'Sem mensagem' }}
                    </div>
                </a>
            @empty
                <div style="font-size:13px;color:#9ca3af;">Nenhuma conversa aberta.</div>
            @endforelse
        </div>
    </aside>

    <section class="erpro-card">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;margin-bottom:16px;">
            <div>
                <div style="font-size:18px;font-weight:700;color:#111827;">{{ $displayName }}</div>
                <div style="font-size:13px;color:#6b7280;">
                    {{ $displaySubtitle }}
                    @if($internalReferenceCode)
                        · {{ $internalReferenceCode }}
                    @endif
                </div>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;">
                <span class="badge-erpro badge-blue">{{ $conversation->currentDepartment?->name }}</span>
                <span id="conversationStatusBadge" class="badge-erpro {{ $conversation->status === 'closed' ? 'badge-gray' : 'badge-green' }}" data-status-code="{{ $conversation->status }}">{{ \App\Models\Conversation::statusLabel($conversation->status) }}</span>
                <span class="badge-erpro {{ $isDepartmentOpen ? 'badge-green' : 'badge-yellow' }}">
                    {{ $isDepartmentOpen ? 'Dentro do horário' : 'Fora do horário' }}
                </span>
            </div>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
            <div style="padding:10px 12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;min-width:220px;">
                <div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;">Fila atual</div>
                <div style="font-size:13px;color:#0f172a;margin-top:4px;">
                    {{ $conversation->currentDepartment?->name }} · {{ $conversation->assignedUser?->name ?? 'Aguardando atribuição' }}
                </div>
            </div>
            <div style="padding:10px 12px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;flex:1 1 260px;">
                <div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;">Visibilidade do histórico</div>
                <div style="font-size:13px;color:#0f172a;margin-top:4px;">
                    O histórico exibido respeita o departamento do atendimento e a hierarquia do usuário logado.
                </div>
            </div>
        </div>

        <div class="message-thread" id="messageThread">
            @forelse($visibleMessages as $message)
                @if($lastViewedInboundMessageId && $message->id === $lastViewedInboundMessageId)
                    <div class="viewed-marker" id="lastViewedInboundMarker" data-viewed-after-message-id="{{ $message->id }}" style="display:flex;align-items:center;gap:10px;margin:14px 0;color:#2563eb;font-size:12px;font-weight:700;">
                        <span style="height:1px;background:#bfdbfe;flex:1;"></span>
                        <span>Última mensagem do cliente visualizada</span>
                        <span style="height:1px;background:#bfdbfe;flex:1;"></span>
                    </div>
                @endif
                @include('conversations.partials.message-bubble', ['message' => $message])
            @empty
                <div style="text-align:center;color:#9ca3af;padding:40px 0;">
                    <i class="bi bi-chat-dots" style="font-size:32px;display:block;margin-bottom:8px;"></i>
                    Nenhuma mensagem salva.
                </div>
            @endforelse
        </div>

        <div id="chatFeedback" style="display:none;margin-top:12px;"></div>

        <form id="replyForm" method="POST" action="{{ route('conversations.messages.store', $conversation) }}" style="margin-top:16px;">
            @csrf
            <label class="form-label-erpro">Resposta</label>
            <div style="position:relative;">
            <textarea id="replyBody" name="body" rows="3" class="form-control-erpro" placeholder="Digite sua resposta..." @disabled(! $canReply)>{{ old('body') }}</textarea>
                <div id="messageVariableMenu" style="display:none;position:absolute;left:0;right:0;bottom:calc(100% + 8px);z-index:20;background:#fff;border:1px solid #dbe3f0;border-radius:14px;box-shadow:0 12px 32px rgba(15,23,42,.16);padding:8px;max-height:220px;overflow:auto;"></div>
                <div id="manualTemplateMenu" style="display:none;position:absolute;left:0;right:0;bottom:calc(100% + 8px);z-index:21;background:#fff;border:1px solid #dbe3f0;border-radius:14px;box-shadow:0 12px 32px rgba(15,23,42,.16);padding:8px;max-height:280px;overflow:auto;"></div>
            </div>
            <input type="hidden" id="replyTemplateId" name="message_template_id" value="">
            <input type="file" id="replyAttachment" name="attachment" accept="{{ $attachmentAccept }}" style="display:none;" @disabled(! $canReply)>
            <div id="replyTemplateInfo" style="display:none;margin-top:10px;padding:10px 12px;border:1px dashed #bfdbfe;border-radius:12px;background:#eff6ff;color:#1d4ed8;font-size:12px;">
                Template aplicado: <strong id="replyTemplateName"></strong>
                <button type="button" id="clearReplyTemplate" style="border:0;background:transparent;color:#1d4ed8;font-weight:700;margin-left:8px;">remover vínculo</button>
            </div>
            <div id="replyAttachmentInfo" style="display:none;margin-top:10px;padding:10px 12px;border:1px dashed #cbd5e1;border-radius:12px;background:#f8fafc;">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;">
                    <div style="min-width:0;">
                        <strong style="display:block;font-size:13px;color:#0f172a;">Arquivo selecionado</strong>
                        <span id="replyAttachmentName" style="display:block;font-size:12px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"></span>
                    </div>
                    <button type="button" id="clearReplyAttachment" class="btn-outline-erpro" style="padding:5px 9px;font-size:12px;">
                        <i class="bi bi-x-lg"></i> Remover
                    </button>
                </div>
                <div style="font-size:12px;color:#64748b;margin-top:8px;">
                    {{ $attachmentRulesSummary }}
                </div>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:10px;">
                <div style="font-size:12px;color:#6b7280;">
                    @if($canReply)
                        Enter envia. Shift + Enter pula linha. Digite <code>/</code> para inserir variáveis.
                    @else
                        Você não pode responder este atendimento no momento.
                    @endif
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <button id="replyTemplateButton" type="button" class="btn-outline-erpro" @disabled(! $canReply || $manualMessageTemplates->isEmpty())>
                        <i class="bi bi-chat-square-text"></i> Templates
                    </button>
                    <button id="replyAttachButton" type="button" class="btn-outline-erpro" @disabled(! $canReply)>
                        <i class="bi bi-paperclip"></i> Anexar
                    </button>
                    @if($conversation->currentDepartment?->paymentMethodEnabled('pix'))
                        <button id="quickChargeButton" type="button" class="btn-outline-erpro" @disabled(! $canReply)>
                            <i class="bi bi-qr-code"></i> Gerar PIX
                        </button>
                    @endif
                    @if($conversation->currentDepartment?->event_table_sales_enabled && $conversation->currentDepartment?->paymentMethodEnabled('pix'))
                        <button id="eventSaleButton" type="button" class="btn-outline-erpro" @disabled(! $canReply)>
                            <i class="bi bi-grid-3x3-gap"></i> Venda de evento
                        </button>
                    @endif
                    <button id="replySubmitButton" type="submit" class="btn-primary-erpro" @disabled(! $canReply)>
                        <i class="bi bi-send"></i> Enviar
                    </button>
                </div>
            </div>
        </form>
    </section>

@include('conversations.partials.contact-sidebar')
</div>

@if($canEditContact)
@include('conversations.partials.contact-edit-modal')
@endif
@include('conversations.partials.transfer-modal')
@endsection

@push('scripts')
<script>
    const thread = document.getElementById('messageThread');
    if (thread) thread.scrollTop = thread.scrollHeight;

    const renderedMessages = thread ? Array.from(thread.querySelectorAll('[data-message-id]')) : [];
    let lastMessageId = Number(renderedMessages.at(-1)?.dataset.messageId || 0);
    const latestMessagesUrl = @json(route('conversations.messages.latest', $conversation));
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
    const attachmentStoreUrl = @json(route('conversations.attachments.store', $conversation));
    let activeVariableIndex = 0;
    let filteredVariables = [];
    let currentVariableMatch = null;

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
        chatFeedback.innerHTML = `<i class="bi ${type === 'error' ? 'bi-exclamation-circle-fill' : 'bi-check-circle-fill'}"></i> ${text}`;

        window.setTimeout(() => {
            chatFeedback.style.display = 'none';
        }, 4500);
    }

    async function fetchLatestMessages() {
        if (!thread || document.hidden) return;

        try {
            const watchIds = Array.from(thread.querySelectorAll('[data-message-status="pending"], [data-message-status="failed"]'))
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

    setInterval(fetchLatestMessages, 3000);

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
