const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/settings/whatsapp-instances/partials/qr-onboarding.blade.php'), 'utf8');
const source = blade.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/@json\(route\('[^']+'\)\)/g, JSON.stringify('/connect'));

function setup({responses = [{connected: true}], crypto = true, confirmOrganization = true} = {}) {
    const nodes = {};
    const requests = [];
    const polls = [];
    const contexts = [];
    let reloads = 0;
    let sequence = 0;
    const node = id => nodes[id] ||= {
        value: '', hidden: false, disabled: false, handlers: {}, dataset: {organizationId: '6'},
        addEventListener(event, handler) { this.handlers[event] = handler; }
    };
    node('whatsappOnboardingConfirmOrganization').checked = confirmOrganization;
    vm.runInNewContext(source, {
        document: {
            getElementById: node,
            querySelectorAll: () => [],
            querySelector: () => ({content: 'csrf-token'})
        },
        window: {crypto: crypto ? {randomUUID: () => `00000000-0000-4000-8000-${String(++sequence).padStart(12, '0')}`} : null,
            location: {origin: 'https://felitalk.test', reload() { reloads++; }}},
        fetch: async (url, options) => {
            contexts.push(options.headers['X-Organization-ID']);
            if (options.method !== 'POST') {
                polls.push(url);
                return {ok: true, json: async () => ({connected: false})};
            }
            requests.push(JSON.parse(options.body));
            const response = responses.shift() || {connected: true};
            if (response instanceof Error) throw response;
            const body = await response;
            return {ok: true, json: async () => body};
        },
        AbortController, URL,
        setTimeout: () => 1, clearTimeout() {}, setInterval: () => 1, clearInterval() {}
    });
    return {
        node, requests, polls, contexts,
        reloads: () => reloads,
        open: (id, intent = 'add') => node('whatsappOnboardingModal').handlers['show.bs.modal']({relatedTarget: {dataset: id ? {instanceId: id} : {connectionIntent: intent}}}),
        close: () => node('whatsappOnboardingModal').handlers['hidden.bs.modal'](),
        retry: () => node('whatsappOnboardingRetry').handlers.click(),
        submit: async () => {
            node('whatsappOnboardingForm').handlers.submit({preventDefault() {}});
            await new Promise(resolve => setImmediate(resolve));
        }
    };
}

test('new QR channel sends a trimmed internal name or optional null', async () => {
    for (const [value, expected] of [['  Comercial São Paulo  ', 'Comercial São Paulo'], ['   ', null]]) {
        const ui = setup();
        ui.open();
        ui.node('whatsappOnboardingName').value = value;
        await ui.submit();
        assert.equal(ui.requests[0].name, expected);
        assert.equal(ui.requests[0].instance_id, null);
        assert.equal(ui.requests[0].mode, 'qr');
        assert.equal(ui.requests[0].intent, 'add');
        assert.match(ui.requests[0].attempt_id, /^[0-9a-f-]{36}$/);
        assert.equal(ui.node('whatsappOnboardingName').disabled, false);
    }
});

test('explicit reconnect hides creation name and does not submit a rename', async () => {
    const ui = setup();
    ui.node('whatsappOnboardingName').value = 'Nome de outra tentativa';
    ui.open('42');
    assert.equal(ui.node('whatsappOnboardingNameBlock').hidden, true);
    assert.equal(ui.node('whatsappOnboardingName').disabled, true);
    await ui.submit();
    assert.equal(ui.requests[0].name, null);
    assert.equal(ui.requests[0].instance_id, '42');
    assert.equal(ui.requests[0].intent, 'reconnect');
    assert.equal(ui.requests[0].attempt_id, null);
    ui.open();
    assert.equal(ui.node('whatsappOnboardingNameBlock').hidden, false);
    assert.equal(ui.node('whatsappOnboardingName').disabled, false);
    assert.equal(ui.node('whatsappOnboardingForm').hidden, false);
    assert.equal(ui.node('whatsappOnboardingResult').hidden, true);
});

test('add retry and reopen retain attempt identity while polling only the returned channel', async () => {
    const ui = setup({responses: [
        {instance_id: 77, qr_code: 'data:image/png;base64,qr'},
        {instance_id: 77, qr_code: 'data:image/png;base64,qr'},
        {instance_id: 77, qr_code: 'data:image/png;base64,qr'}
    ]});
    ui.open();
    await ui.submit();
    await ui.retry();
    ui.close();
    ui.open();
    await ui.submit();
    assert.equal(new Set(ui.requests.map(item => item.attempt_id)).size, 1);
    assert.equal(ui.requests.every(item => item.intent === 'add' && item.instance_id === null), true);
    assert.equal(ui.polls.length, 3);
    assert.equal(ui.polls.every(url => new URL(url).searchParams.get('instance_id') === '77'), true);
});

test('lost response retry reuses the original creation attempt', async () => {
    const ui = setup({responses: [new Error('lost response'), {instance_id: 77, connected: true}]});
    ui.open();
    await ui.submit();
    assert.equal(ui.node('whatsappOnboardingForm').hidden, false);
    await ui.submit();
    assert.equal(ui.requests[0].attempt_id, ui.requests[1].attempt_id);
    assert.equal(ui.requests[1].instance_id, null);
});

test('late response from a closed modal cannot reload or overwrite a different reconnect', async () => {
    let finish;
    const oldResponse = new Promise(resolve => { finish = resolve; });
    const ui = setup({responses: [oldResponse, {instance_id: 42, qr_code: 'current-qr'}]});
    ui.open();
    await ui.submit();
    ui.close();
    ui.open('42');
    await ui.submit();
    finish({instance_id: 77, connected: true});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.reloads(), 0);
    assert.equal(ui.node('whatsappOnboardingQr').src, 'current-qr');
    assert.equal(ui.requests[1].instance_id, '42');
    assert.equal(ui.polls.every(url => new URL(url).searchParams.get('instance_id') === '42'), true);
});

test('UUID fallback remains compatible with backend validation', async () => {
    const ui = setup({crypto: false});
    ui.open();
    await ui.submit();
    assert.match(ui.requests[0].attempt_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
});

test('connect retries and polling preserve the tenant rendered with the screen', async () => {
    const ui = setup({responses: [{instance_id: 77, qr_code: 'fake'}, {instance_id: 77, qr_code: 'fake'}]});
    ui.open();
    await ui.submit();
    ui.node('whatsappOnboardingForm').dataset.organizationId = '7';
    await ui.retry();
    assert.equal(ui.contexts.length, 4);
    assert.equal(ui.contexts.every(value => value === '6'), true);
});

test('QR generation requires explicit confirmation of the company on screen', async () => {
    const ui = setup({confirmOrganization: false});
    ui.open();
    await ui.submit();
    assert.equal(ui.requests.length, 0);
    assert.match(ui.node('whatsappOnboardingError').textContent, /Confirme a empresa/);
    ui.node('whatsappOnboardingConfirmOrganization').checked = true;
    await ui.submit();
    assert.equal(ui.requests[0].confirm_organization, true);
});
