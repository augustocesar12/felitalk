(() => {
    const script = document.currentScript;
    const button = document.getElementById('metaSignupButton');
    const status = document.getElementById('metaSignupStatus');
    const nameInput = document.getElementById('metaSignupName');
    if (!button || !status || !script) return;
    const organizationId = script.dataset.organizationId;

    let publicConfig = null;
    let authorizationCode = null;
    let signupData = null;
    let connectionMode = null;
    let instanceName = null;
    let submitting = false;
    let submitted = false;
    let active = false;
    let attempt = 0;
    let attemptId = null;
    let waitTimer = null;

    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const postDiagnostic = data => {
        if (!script.dataset.diagnosticsUrl || !attemptId) return;
        fetch(script.dataset.diagnosticsUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Organization-ID': organizationId
            },
            credentials: 'same-origin',
            keepalive: true,
            body: JSON.stringify({attempt_id: attemptId, ...data})
        }).catch(() => {});
    };
    const oauthStatus = value => ['connected', 'not_authorized', 'unknown'].includes(value) ? value : 'other';

    const setStatus = (message, error = false) => {
        status.textContent = message;
        status.style.color = error ? '#b91c1c' : '#475569';
    };
    const stopWaiting = () => {
        if (waitTimer !== null) clearTimeout(waitTimer);
        waitTimer = null;
    };
    const fail = message => {
        active = false;
        stopWaiting();
        button.disabled = false;
        setStatus(message, true);
    };
    const waitForCounterpart = () => {
        if (waitTimer !== null || !active || submitting) return;
        waitTimer = setTimeout(() => {
            const missing = !authorizationCode ? 'authorization_code' : !signupData?.waba_id ? 'waba_data' : 'phone_number';
            const missingLabel = missing === 'authorization_code'
                ? 'o código de autorização'
                : missing === 'waba_data'
                    ? 'os dados da conta WhatsApp'
                    : 'o número de telefone';
            postDiagnostic({stage: 'counterpart_timeout', missing});
            fail(`A Meta não devolveu ${missingLabel}. Inicie uma nova conexão.`);
        }, 90000);
    };
    const loadSdk = () => new Promise((resolve, reject) => {
        if (window.FB) return resolve();
        window.fbAsyncInit = resolve;
        const sdk = document.createElement('script');
        sdk.src = 'https://connect.facebook.net/pt_BR/sdk.js';
        sdk.async = true;
        sdk.defer = true;
        sdk.crossOrigin = 'anonymous';
        sdk.onerror = () => reject(new Error('Não foi possível carregar a janela segura da Meta.'));
        document.head.appendChild(sdk);
    });

    const trySubmitConnection = async () => {
        if (!active || submitting || submitted || !authorizationCode || !signupData?.waba_id || !connectionMode) return;
        if (connectionMode === 'cloud_api' && !signupData.phone_number_id) return;
        submitting = true;
        submitted = true;
        stopWaiting();
        setStatus('Validando a autorização e configurando o webhook…');
        try {
            const response = await fetch(script.dataset.connectUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Organization-ID': organizationId
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    code: authorizationCode,
                    waba_id: String(signupData.waba_id),
                    phone_number_id: signupData.phone_number_id ? String(signupData.phone_number_id) : null,
                    connection_mode: connectionMode,
                    name: instanceName,
                    onboarding_token: publicConfig.onboarding_token,
                    ...(script.dataset.returnTo ? {return_to: script.dataset.returnTo} : {})
                })
            });
            const body = await response.json();
            if (!response.ok) throw new Error(body.message || 'A Meta não concluiu a conexão.');
            setStatus(body.message);
            window.location.assign(body.redirect_url);
        } catch (error) {
            fail(error.message || 'Não foi possível concluir a conexão.');
        } finally {
            submitting = false;
        }
    };

    window.addEventListener('message', event => {
        if (!active || !/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/i.test(event.origin)) return;
        let payload = event.data;
        if (typeof payload === 'string') {
            try { payload = JSON.parse(payload); } catch (_) { return; }
        }
        if (payload?.type !== 'WA_EMBEDDED_SIGNUP') return;
        if (payload.event === 'FINISH' || payload.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') {
            signupData = payload.data || {};
            connectionMode = payload.event === 'FINISH' ? 'cloud_api' : 'coexistence';
            postDiagnostic({
                stage: 'embedded_signup_event',
                embedded_event: payload.event,
                has_waba_id: Boolean(signupData.waba_id),
                has_phone_number_id: Boolean(signupData.phone_number_id),
                connection_mode: connectionMode
            });
            setStatus('Configuração concluída na Meta. Aguardando autorização…');
            waitForCounterpart();
            trySubmitConnection();
        } else if (payload.event === 'CANCEL') {
            postDiagnostic({stage: 'embedded_signup_event', embedded_event: 'CANCEL'});
            fail('Conexão cancelada antes da conclusão.');
        } else if (payload.event === 'ERROR') {
            postDiagnostic({stage: 'embedded_signup_event', embedded_event: 'ERROR'});
            fail('A Meta informou um erro durante a configuração.');
        }
    });

    button.addEventListener('click', async () => {
        if (nameInput && !nameInput.reportValidity()) return;
        instanceName = nameInput?.value.trim() || null;
        const currentAttempt = ++attempt;
        attemptId = `${Date.now()}-${currentAttempt}-${Math.random().toString(36).slice(2, 14)}`;
        button.disabled = true;
        active = false;
        stopWaiting();
        authorizationCode = null;
        signupData = null;
        connectionMode = null;
        submitting = false;
        submitted = false;
        setStatus('Abrindo o ambiente seguro da Meta…');
        try {
            const response = await fetch(script.dataset.configurationUrl, {
                headers: {'Accept': 'application/json', 'X-Organization-ID': organizationId}, credentials: 'same-origin'
            });
            publicConfig = await response.json();
            if (!response.ok) throw new Error(publicConfig.message || 'Conexão indisponível.');
            await loadSdk();
            if (currentAttempt !== attempt) return;
            window.FB.init({appId: publicConfig.app_id, cookie: true, xfbml: false, version: publicConfig.graph_version});
            active = true;
            postDiagnostic({stage: 'signup_started'});
            window.FB.login(login => {
                if (!active || currentAttempt !== attempt || submitted) return;
                const code = login?.authResponse?.code;
                postDiagnostic({
                    stage: 'oauth_callback',
                    oauth_status: oauthStatus(login?.status),
                    has_auth_response: Boolean(login?.authResponse),
                    has_code: Boolean(code)
                });
                if (code) {
                    authorizationCode = code;
                    setStatus('Autorização recebida. Aguardando os dados da conta…');
                    trySubmitConnection();
                }
                // A Meta pode chamar este callback com status=unknown antes do evento final.
                waitForCounterpart();
            }, {
                config_id: publicConfig.configuration_id,
                auth_type: 'rerequest',
                response_type: 'code',
                override_default_response_type: true,
                extras: {version: 'v4', setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3'}
            });
        } catch (error) {
            if (currentAttempt === attempt) {
                postDiagnostic({stage: 'client_error'});
                fail(error.message || 'Não foi possível abrir a Meta.');
            }
        }
    });
})();
