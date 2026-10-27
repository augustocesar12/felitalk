<div class="modal fade" id="whatsappOnboardingModal" tabindex="-1" aria-labelledby="whatsappOnboardingModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content" style="border:0;border-radius:18px;overflow:hidden;">
            <div class="modal-header" style="padding:22px 24px;">
                <div>
                    <h5 class="modal-title" id="whatsappOnboardingModalLabel">Conectar pelo aplicativo</h5>
                    <div style="font-size:12.5px;color:#6b7280;margin-top:3px;">Use o QR Code ou, se preferir, um código numérico.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body" style="padding:24px;">
                <div style="margin-bottom:16px;font-size:13px;color:#475569;">
                    Empresa deste canal: <strong>{{ auth()->user()?->organization?->name }}</strong>.
                    Confira a empresa antes de escanear; não use o telefone de outro cliente.
                </div>
                <form id="whatsappOnboardingForm" data-organization-id="{{ auth()->user()?->organization_id }}">
                    @csrf
                    <label style="display:flex;gap:8px;align-items:flex-start;margin-bottom:16px;font-size:13px;">
                        <input type="checkbox" id="whatsappOnboardingConfirmOrganization" required>
                        <span>Confirmo que este telefone será cadastrado em <strong>{{ auth()->user()?->organization?->name }}</strong>.</span>
                    </label>
                    <div id="whatsappOnboardingNameBlock" style="margin-bottom:18px;">
                        <label class="form-label-erpro" for="whatsappOnboardingName">Nome do novo canal (opcional)</label>
                        <input type="text" name="name" id="whatsappOnboardingName" class="form-control-erpro" maxlength="255" placeholder="Ex.: Comercial ou Suporte">
                        <div style="font-size:12px;color:#6b7280;margin-top:6px;">Se uma conexão existente for retomada, seu nome será mantido. Para renomeá-la, use Preferências.</div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:18px;">
                        <button type="button" class="btn-primary-erpro whatsapp-pairing-mode" data-mode="qr" style="justify-content:center;">
                            <i class="bi bi-qr-code"></i> QR Code
                        </button>
                        <button type="button" class="btn-outline-erpro whatsapp-pairing-mode" data-mode="pairing_code" style="justify-content:center;">
                            <i class="bi bi-phone"></i> Código no celular
                        </button>
                    </div>
                    <input type="hidden" name="mode" id="whatsappOnboardingMode" value="qr">
                    <div id="whatsappOnboardingPhoneBlock" hidden>
                        <label class="form-label-erpro" for="whatsappOnboardingPhone">Telefone com DDD</label>
                        <input type="tel" name="phone" id="whatsappOnboardingPhone" class="form-control-erpro" placeholder="(11) 99999-9999" autocomplete="tel">
                        <div style="font-size:12px;color:#6b7280;margin-top:6px;">No WhatsApp, escolha “Conectar com número de telefone” e informe o código exibido.</div>
                    </div>
                    <div id="whatsappOnboardingQrHelp" style="font-size:13px;color:#475569;background:#f4f7f8;border-radius:12px;padding:13px 14px;line-height:1.5;">
                        No celular, abra o WhatsApp e acesse <strong>Dispositivos conectados</strong> → <strong>Conectar dispositivo</strong>. Depois, escaneie o QR Code que será exibido aqui.
                    </div>
                    <button type="submit" id="whatsappOnboardingSubmit" class="btn-primary-erpro" style="width:100%;justify-content:center;margin-top:20px;">
                        Gerar QR Code <i class="bi bi-arrow-right"></i>
                    </button>
                </form>

                <div id="whatsappOnboardingResult" hidden style="text-align:center;">
                    <div id="whatsappOnboardingSpinner" style="padding:16px 0;">
                        <div class="spinner-border text-success" role="status"></div>
                        <div style="font-size:13px;color:#6b7280;margin-top:10px;">Preparando sua conexão...</div>
                    </div>
                    <img id="whatsappOnboardingQr" alt="QR Code para conectar o WhatsApp" hidden style="width:280px;max-width:100%;margin:0 auto 14px;border:1px solid #e2e8f0;border-radius:14px;padding:8px;background:#fff;">
                    <div id="whatsappOnboardingPairing" hidden style="font-size:28px;font-weight:800;letter-spacing:.12em;color:#111827;background:#f4f7f8;border-radius:14px;padding:16px;margin-bottom:14px;"></div>
                    <h6 id="whatsappOnboardingTitle" style="font-weight:800;margin-bottom:7px;">Finalize no seu WhatsApp</h6>
                    <p id="whatsappOnboardingMessage" style="font-size:13px;color:#6b7280;line-height:1.55;margin:0;">Aguardando o QR Code...</p>
                    <button type="button" id="whatsappOnboardingRetry" class="btn-outline-erpro" hidden style="margin:16px auto 0;">
                        <i class="bi bi-arrow-clockwise"></i> Gerar novamente
                    </button>
                </div>

                <div id="whatsappOnboardingError" hidden style="margin-top:16px;background:#fff1f1;color:#b42318;border-radius:10px;padding:12px 14px;font-size:13px;"></div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(() => {
    const form = document.getElementById('whatsappOnboardingForm');
    if (!form) return;
    const organizationId = form.dataset.organizationId;
    const confirmOrganization = document.getElementById('whatsappOnboardingConfirmOrganization');

    const result = document.getElementById('whatsappOnboardingResult');
    const errorBox = document.getElementById('whatsappOnboardingError');
    const qrImage = document.getElementById('whatsappOnboardingQr');
    const pairingCode = document.getElementById('whatsappOnboardingPairing');
    const spinner = document.getElementById('whatsappOnboardingSpinner');
    const modeInput = document.getElementById('whatsappOnboardingMode');
    const phoneInput = document.getElementById('whatsappOnboardingPhone');
    const nameInput = document.getElementById('whatsappOnboardingName');
    const nameBlock = document.getElementById('whatsappOnboardingNameBlock');
    const phoneBlock = document.getElementById('whatsappOnboardingPhoneBlock');
    const qrHelp = document.getElementById('whatsappOnboardingQrHelp');
    const submit = document.getElementById('whatsappOnboardingSubmit');
    const retry = document.getElementById('whatsappOnboardingRetry');
    const title = document.getElementById('whatsappOnboardingTitle');
    const message = document.getElementById('whatsappOnboardingMessage');
    let statusTimer = null;
    let expiryTimer = null;
    let emptyPolls = 0;
    let loading = false;
    let correlationId = null;
    let selectedInstanceId = null;
    let connectionIntent = 'resume';
    let creationAttemptId = null;
    let modalGeneration = 0;

    const requestId = () => window.crypto?.randomUUID?.() || 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, value => {
        const random = Math.floor(Math.random() * 16);
        return (value === 'x' ? random : (random & 3) | 8).toString(16);
    });
    const fetchWithTimeout = async (url, options = {}, timeoutMs = 20000) => {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), timeoutMs);
        try {
            return await fetch(url, {...options, signal: controller.signal});
        } finally {
            clearTimeout(timeout);
        }
    };

    const setLoading = value => {
        loading = value;
        submit.disabled = value;
        retry.disabled = value;
        document.querySelectorAll('.whatsapp-pairing-mode').forEach(button => button.disabled = value);
    };

    const selectMode = mode => {
        modeInput.value = mode;
        phoneBlock.hidden = mode !== 'pairing_code';
        qrHelp.hidden = mode !== 'qr';
        phoneInput.required = mode === 'pairing_code';
        submit.innerHTML = mode === 'qr'
            ? 'Gerar QR Code <i class="bi bi-arrow-right"></i>'
            : 'Gerar código <i class="bi bi-arrow-right"></i>';
        document.querySelectorAll('.whatsapp-pairing-mode').forEach(button => {
            button.classList.toggle('btn-primary-erpro', button.dataset.mode === mode);
            button.classList.toggle('btn-outline-erpro', button.dataset.mode !== mode);
        });
    };

    const renderPairing = data => {
        result.hidden = false;
        spinner.hidden = true;
        let rendered = false;

        if (data.qr_code) {
            qrImage.src = data.qr_code;
            qrImage.hidden = false;
            pairingCode.hidden = true;
            title.textContent = 'Escaneie o QR Code';
            message.textContent = 'No WhatsApp, abra Dispositivos conectados e toque em Conectar dispositivo.';
            rendered = true;
        } else if (data.pairing_code) {
            pairingCode.textContent = data.pairing_code;
            pairingCode.hidden = false;
            qrImage.hidden = true;
            title.textContent = 'Digite este código no WhatsApp';
            message.textContent = 'Em Dispositivos conectados, escolha Conectar com número de telefone.';
            rendered = true;
        }

        if (rendered) {
            emptyPolls = 0;
            retry.hidden = true;
            if (data.expires_at) {
                clearTimeout(expiryTimer);
                const remaining = Math.max(0, new Date(data.expires_at).getTime() - Date.now());
                expiryTimer = setTimeout(() => {
                    qrImage.hidden = true;
                    pairingCode.hidden = true;
                    title.textContent = 'Código expirado';
                    message.textContent = 'Gere um novo código para continuar a conexão.';
                    retry.hidden = false;
                    clearInterval(statusTimer);
                }, remaining);
            }
        } else if (++emptyPolls >= 5) {
            title.textContent = 'O QR Code ainda não ficou disponível';
            message.textContent = 'Gere novamente. Se continuar, a conexão do WhatsApp pode estar temporariamente indisponível.';
            retry.hidden = false;
        }
    };

    const pollStatus = async () => {
        const generation = modalGeneration;
        const instanceId = selectedInstanceId;
        if (!instanceId) return;
        try {
            const statusUrl = new URL(@json(route('onboarding.whatsapp.status')), window.location.origin);
            statusUrl.searchParams.set('instance_id', instanceId);
            const response = await fetchWithTimeout(statusUrl.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Correlation-ID': correlationId || requestId(),
                    'X-Organization-ID': organizationId,
                },
                credentials: 'same-origin',
            }, 12000);
            const data = await response.json();
            if (generation !== modalGeneration) return;
            if (!response.ok) {
                if (data.code === 'organization_context_changed') {
                    clearInterval(statusTimer);
                    clearTimeout(expiryTimer);
                    qrImage.hidden = true;
                    pairingCode.hidden = true;
                    spinner.hidden = true;
                    retry.hidden = true;
                    errorBox.textContent = data.message;
                    errorBox.hidden = false;
                }
                return;
            }

            if (data.connected) {
                clearInterval(statusTimer);
                title.textContent = 'WhatsApp conectado';
                message.textContent = 'A conexão foi concluída. A página será atualizada agora.';
                qrImage.hidden = true;
                pairingCode.hidden = true;
                retry.hidden = true;
                setTimeout(() => { if (generation === modalGeneration) window.location.reload(); }, 1200);
                return;
            }

            if (data.status === 'expired') {
                clearInterval(statusTimer);
                qrImage.hidden = true;
                pairingCode.hidden = true;
                title.textContent = 'Código expirado';
                message.textContent = data.message || 'Gere um novo código para continuar.';
                retry.hidden = false;
                return;
            }

            renderPairing(data);
        } catch (_) {
            // O polling é auxiliar: uma falha temporária nunca bloqueia o atendimento.
        }
    };

    const startConnection = async () => {
        if (loading) return;
        if (!confirmOrganization.checked) {
            errorBox.textContent = 'Confirme a empresa antes de conectar o telefone.';
            errorBox.hidden = false;
            return;
        }
        const generation = modalGeneration;
        setLoading(true);
        correlationId = requestId();
        errorBox.hidden = true;
        form.hidden = true;
        result.hidden = false;
        spinner.hidden = false;
        qrImage.hidden = true;
        pairingCode.hidden = true;
        retry.hidden = true;
        emptyPolls = 0;
        title.textContent = 'Finalize no seu WhatsApp';
        message.textContent = modeInput.value === 'qr' ? 'Gerando um QR Code seguro...' : 'Gerando o código numérico...';

        try {
            const response = await fetchWithTimeout(@json(route('onboarding.whatsapp.connect')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Correlation-ID': correlationId,
                    'X-Organization-ID': organizationId,
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    mode: modeInput.value, phone: phoneInput.value, intent: connectionIntent,
                    confirm_organization: confirmOrganization.checked,
                    instance_id: connectionIntent === 'add' ? null : selectedInstanceId,
                    attempt_id: connectionIntent === 'add' ? creationAttemptId : null,
                    name: connectionIntent === 'reconnect' ? null : nameInput.value.trim() || null,
                }),
            }, 20000);
            const data = await response.json();
            if (generation !== modalGeneration) return;
            correlationId = data.correlation_id || correlationId;
            if (data.instance_id) selectedInstanceId = data.instance_id;
            if (!response.ok) {
                const reference = data.correlation_id ? ` Referência: ${data.correlation_id}.` : '';
                throw new Error((data.message || 'Não foi possível iniciar a conexão.') + reference);
            }

            if (data.connected) {
                title.textContent = 'WhatsApp conectado';
                message.textContent = 'A sessão já está autenticada. Atualizando a página...';
                spinner.hidden = true;
                window.location.reload();
                return;
            }

            renderPairing(data);
            clearInterval(statusTimer);
            statusTimer = setInterval(pollStatus, 4000);
            pollStatus();
        } catch (error) {
            if (generation !== modalGeneration) return;
            form.hidden = false;
            result.hidden = true;
            errorBox.textContent = error.name === 'AbortError'
                ? 'A solicitação demorou mais que o esperado. Tente novamente.'
                : error.message;
            errorBox.hidden = false;
        } finally {
            if (generation === modalGeneration) setLoading(false);
        }
    };

    document.querySelectorAll('.whatsapp-pairing-mode').forEach(button => {
        button.addEventListener('click', () => selectMode(button.dataset.mode));
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        startConnection();
    });
    retry.addEventListener('click', startConnection);
    document.getElementById('whatsappOnboardingModal')?.addEventListener('show.bs.modal', event => {
        modalGeneration++;
        clearInterval(statusTimer);
        clearTimeout(expiryTimer);
        selectedInstanceId = event.relatedTarget?.dataset.instanceId || null;
        connectionIntent = selectedInstanceId ? 'reconnect' : event.relatedTarget?.dataset.connectionIntent || 'resume';
        if (connectionIntent === 'add') creationAttemptId ||= requestId();
        nameBlock.hidden = connectionIntent === 'reconnect';
        nameInput.disabled = connectionIntent === 'reconnect';
        document.getElementById('whatsappOnboardingModalLabel').textContent = connectionIntent === 'add' ? 'Adicionar canal pelo aplicativo' : 'Conectar pelo aplicativo';
        form.hidden = false;
        result.hidden = true;
        errorBox.hidden = true;
        qrImage.hidden = true;
        pairingCode.hidden = true;
        retry.hidden = true;
        setLoading(false);
    });
    document.getElementById('whatsappOnboardingModal')?.addEventListener('hidden.bs.modal', () => {
        modalGeneration++;
        clearInterval(statusTimer);
        clearTimeout(expiryTimer);
        setLoading(false);
    });
    selectMode('qr');
})();
</script>
@endpush
