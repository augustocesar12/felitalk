const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/settings/whatsapp-instances/partials/qr-onboarding.blade.php'), 'utf8');
const source = blade.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/@json\(route\('[^']+'\)\)/g, JSON.stringify('/connect'));

function setup() {
    const nodes = {};
    const requests = [];
    const node = id => nodes[id] ||= {
        value: '', hidden: false, disabled: false, handlers: {},
        addEventListener(event, handler) { this.handlers[event] = handler; }
    };
    vm.runInNewContext(source, {
        document: {
            getElementById: node,
            querySelectorAll: () => [],
            querySelector: () => ({content: 'csrf-token'})
        },
        window: {crypto: {randomUUID: () => 'test-request'}, location: {origin: 'https://felitalk.test', reload() {}}},
        fetch: async (_, options) => {
            requests.push(JSON.parse(options.body));
            return {ok: true, json: async () => ({connected: true})};
        },
        AbortController, URL,
        setTimeout: () => 1, clearTimeout() {}, setInterval: () => 1, clearInterval() {}
    });
    return {
        node, requests,
        open: id => node('whatsappOnboardingModal').handlers['show.bs.modal']({relatedTarget: {dataset: id ? {instanceId: id} : {}}}),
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
    ui.open();
    assert.equal(ui.node('whatsappOnboardingNameBlock').hidden, false);
    assert.equal(ui.node('whatsappOnboardingName').disabled, false);
});
