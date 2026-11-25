<script>
(() => {
    const syncUrl = new URL(@json(route('conversations.sync')), window.location.origin);
    const currentParams = new URLSearchParams(window.location.search);
    const conversationList = document.querySelector('.atende-conversation-list');
    const loadMoreButton = document.querySelector('[data-load-more-conversations]');
    const realtimeStatus = document.getElementById('realtimeStatus');
    let realtimeCursor = Number(@json($realtimeCursor ?? 0));
    let requiresFullSync = true;
    let globalUnreadTotal = Number(@json($stats['unread'] ?? 0));
    let syncInFlight = false;
    let syncQueued = false;
    let reconciliationTimer = null;
    let consecutiveSyncFailures = 0;
    let loadingMoreConversations = false;
    const activePollingDelay = 2000;
    const maximumPollingDelay = 15000;

    currentParams.forEach((value, key) => syncUrl.searchParams.set(key, value));
    @isset($conversation)
    syncUrl.searchParams.set('active_conversation_id', @json($conversation->id));
    @endisset

    function setRealtimeState(state) {
        if (!realtimeStatus) return;
        realtimeStatus.dataset.state = state;
        realtimeStatus.textContent = state === 'connected'
            ? 'Atualização automática ativa'
            : (state === 'syncing' ? 'Sincronizando…' : 'Conexão instável. Tentando sincronizar.');
    }

    function updateDocumentUnread() {
        const cleanTitle = document.title.replace(/^\(\d+\)\s+/, '');
        document.title = globalUnreadTotal > 0 ? `(${globalUnreadTotal}) ${cleanTitle}` : cleanTitle;
    }

    function placeConversation(item) {
        if (!conversationList || !item?.html) return;
        const template = document.createElement('template');
        template.innerHTML = item.html.trim();
        const replacement = template.content.firstElementChild;
        if (!replacement) return;

        const current = conversationList.querySelector(`[data-conversation-id="${item.id}"]`);
        const previousUnread = Number(current?.dataset.unreadCount || 0);
        globalUnreadTotal = Math.max(0, globalUnreadTotal - previousUnread + Number(item.unread_count || 0));
        current?.remove();
        conversationList.querySelector('.atende-empty-list')?.remove();

        const replacementSort = Number(replacement.dataset.sortKey || 0);
        const before = Array.from(conversationList.querySelectorAll('[data-conversation-id]'))
            .find((element) => Number(element.dataset.sortKey || 0) < replacementSort
                || (Number(element.dataset.sortKey || 0) === replacementSort
                    && Number(element.dataset.conversationId) < Number(item.id)));
        conversationList.insertBefore(replacement, before || null);
        replacement.classList.add('is-realtime-updated');
        replacement.addEventListener('animationend', () => replacement.classList.remove('is-realtime-updated'), { once: true });
        updateDocumentUnread();
    }

    function removeConversation(conversationId) {
        const current = conversationList?.querySelector(`[data-conversation-id="${conversationId}"]`);
        if (!current) return;
        globalUnreadTotal = Math.max(0, globalUnreadTotal - Number(current.dataset.unreadCount || 0));
        current.remove();
        updateDocumentUnread();
    }

    function updateLoadMoreState(page, hasMore, beforeId, beforeAt) {
        if (!conversationList || conversationList.dataset.infinite !== '1' || !loadMoreButton) return;
        const nextPage = hasMore ? Number(page || 1) + 1 : 0;
        conversationList.dataset.nextPage = nextPage ? String(nextPage) : '';
        conversationList.dataset.nextBeforeId = nextPage ? String(beforeId || '') : '';
        conversationList.dataset.nextBeforeAt = nextPage ? String(beforeAt || '') : '';
        loadMoreButton.hidden = !nextPage;
        loadMoreButton.disabled = false;
        loadMoreButton.innerHTML = '<i class="bi bi-arrow-down-circle"></i> Carregar mais conversas';
    }

    function loadMoreConversations() {
        const page = Number(conversationList?.dataset.nextPage || 0);
        if (!page || loadingMoreConversations || !loadMoreButton) return;
        loadingMoreConversations = true;
        loadMoreButton.disabled = true;
        loadMoreButton.textContent = 'Carregando…';
        const url = new URL(syncUrl);
        url.searchParams.set('full_sync', '1');
        url.searchParams.set('page', String(page));
        if (conversationList.dataset.nextBeforeId) {
            url.searchParams.set('before_id', conversationList.dataset.nextBeforeId);
            if (conversationList.dataset.nextBeforeAt) url.searchParams.set('before_at', conversationList.dataset.nextBeforeAt);
        }

        window.FeliTalkSync.ajax({
            url: url.toString(),
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 10000,
            headers: { 'Accept': 'application/json' },
        }).then((data) => {
            data.conversations?.forEach(placeConversation);
            globalUnreadTotal = Number(data.unread_total ?? globalUnreadTotal);
            updateDocumentUnread();
            updateLoadMoreState(Number(data.page || page), Boolean(data.has_more), data.next_before_id, data.next_before_at);
        }).catch(() => {
            loadMoreButton.disabled = false;
            loadMoreButton.textContent = 'Tentar carregar novamente';
        }).always(() => {
            loadingMoreConversations = false;
        });
    }

    function pollingDelay() {
        if (!navigator.onLine) return maximumPollingDelay;

        return Math.min(activePollingDelay * Math.max(1, 2 ** consecutiveSyncFailures), maximumPollingDelay);
    }

    function scheduleReconciliation(delay = pollingDelay()) {
        if (reconciliationTimer) window.clearTimeout(reconciliationTimer);
        reconciliationTimer = window.setTimeout(reconcileConversations, delay);
    }

    function reconcileConversations() {
        if (document.hidden || !navigator.onLine) return;
        if (syncInFlight) {
            syncQueued = true;
            return;
        }
        syncInFlight = true;
        let hasMore = false;
        let failed = false;
        setRealtimeState(consecutiveSyncFailures === 0 ? 'connected' : 'syncing');

        const url = new URL(syncUrl);
        url.searchParams.set('cursor', realtimeCursor);
        if (requiresFullSync) {
            url.searchParams.set('full_sync', '1');
            if (conversationList?.dataset.infinite === '1') url.searchParams.set('page', '1');
            url.searchParams.delete('before_id');
            url.searchParams.delete('before_at');
        }
        const knownIds = Array.from(conversationList?.querySelectorAll('[data-conversation-id]') || [])
            .map((element) => element.dataset.conversationId)
            .filter(Boolean)
            .slice(0, 50);
        if (knownIds.length) url.searchParams.set('known_ids', knownIds.join(','));

        window.FeliTalkSync.ajax({
            url: url.toString(),
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 10000,
            headers: { 'Accept': 'application/json' },
        }).then((data) => {
            if (data.requires_full_sync) {
                requiresFullSync = true;
                hasMore = true;
                return;
            }
            if (data.full_sync) {
                conversationList?.replaceChildren();
                requiresFullSync = false;
                updateLoadMoreState(Number(data.page || 1), Boolean(data.has_more), data.next_before_id, data.next_before_at);
                window.dispatchEvent(new Event('felitalk:full-sync'));
            }
            data.removed?.forEach(removeConversation);
            data.conversations?.forEach(placeConversation);
            globalUnreadTotal = Number(data.unread_total ?? globalUnreadTotal);
            const unreadBadge = document.querySelector('[data-filter-count="unread"] span');
            if (unreadBadge) unreadBadge.textContent = globalUnreadTotal;
            updateDocumentUnread();
            realtimeCursor = data.full_sync ? Number(data.cursor || 0) : Math.max(realtimeCursor, Number(data.cursor || 0));
            consecutiveSyncFailures = 0;
            setRealtimeState('connected');
            hasMore = !data.full_sync && Boolean(data.has_more);
        }).catch((xhr, status, error) => {
            failed = true;
            consecutiveSyncFailures = Math.min(4, consecutiveSyncFailures + 1);
            setRealtimeState('degraded');
            console.debug('Nao foi possivel sincronizar os atendimentos agora.', status, error || xhr.status);
        }).always(() => {
            syncInFlight = false;
            if (!failed && (hasMore || syncQueued)) {
                syncQueued = false;
                scheduleReconciliation(0);
            } else {
                syncQueued = false;
                scheduleReconciliation();
            }
        });
    }

    updateDocumentUnread();
    reconcileConversations();

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            requiresFullSync = true;
            scheduleReconciliation(0);
        } else if (reconciliationTimer) {
            window.clearTimeout(reconciliationTimer);
        }
    });
    window.addEventListener('online', () => {
        consecutiveSyncFailures = 0;
        scheduleReconciliation(0);
    });
    loadMoreButton?.addEventListener('click', loadMoreConversations);
    conversationList?.addEventListener('scroll', () => {
        if (conversationList.scrollHeight - conversationList.scrollTop - conversationList.clientHeight < 120) {
            loadMoreConversations();
        }
    }, { passive: true });

})();
</script>
