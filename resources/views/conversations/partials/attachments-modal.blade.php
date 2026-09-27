<div class="modal fade" id="conversationAttachmentsModal" tabindex="-1" aria-labelledby="conversationAttachmentsTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="conversationAttachmentsTitle">Anexos da conversa</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <select class="form-select w-auto" id="attachmentGalleryType" aria-label="Tipo de anexo">
                        <option value="">Todos</option><option value="image">Imagens</option><option value="document">Documentos</option><option value="audio">Áudios</option><option value="video">Vídeos</option>
                    </select>
                    <select class="form-select w-auto" id="attachmentGalleryDirection" aria-label="Direção do anexo">
                        <option value="">Enviados e recebidos</option><option value="inbound">Recebidos</option><option value="outbound">Enviados</option>
                    </select>
                </div>
                <div id="attachmentGalleryContent" aria-live="polite"></div>
            </div>
        </div>
    </div>
</div>
@push('scripts')
<script>
(() => {
    const modal = document.getElementById('conversationAttachmentsModal');
    const content = document.getElementById('attachmentGalleryContent');
    const type = document.getElementById('attachmentGalleryType');
    const direction = document.getElementById('attachmentGalleryDirection');
    let controller;
    async function load(page = 1) {
        controller?.abort();
        controller = new AbortController();
        const signal = controller.signal;
        const url = new URL(@json(route('conversations.attachments.gallery', $conversation)), window.location.origin);
        url.searchParams.set('page', page);
        if (type.value) url.searchParams.set('media_type', type.value);
        if (direction.value) url.searchParams.set('direction', direction.value);
        content.textContent = 'Carregando anexos…';
        content.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('attachment_gallery_failed');
            const data = await response.json();
            if (!signal.aborted) content.innerHTML = data.html;
        } catch (error) {
            if (error.name !== 'AbortError') content.textContent = 'Não foi possível carregar os anexos. Feche e abra novamente para tentar.';
        } finally {
            if (!signal.aborted) content.removeAttribute('aria-busy');
        }
    }
    modal.addEventListener('show.bs.modal', () => load());
    modal.addEventListener('hidden.bs.modal', () => controller?.abort());
    type.addEventListener('change', () => load());
    direction.addEventListener('change', () => load());
    content.addEventListener('click', event => {
        const button = event.target.closest('[data-attachment-page]');
        if (button && !button.disabled) load(Number(button.dataset.attachmentPage));
    });
})();
</script>
@endpush
