const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/meta-embedded-signup.js'), 'utf8');

function setup(returnTo = '', name = null) {
    const handlers = {};
    const requests = [];
    const diagnostics = [];
    const contexts = [];
    const button = {disabled: false, addEventListener: (_, handler) => { handlers.click = handler; }};
    const status = {textContent: '', style: {}};
    const nameInput = name === null ? null : {value: name, reportValidity() { return this.value.length <= 255; }};
    let loginCallback;
    let loginOptions;
    const context = {
        document: {
            currentScript: {dataset: {configurationUrl: '/configuration', diagnosticsUrl: '/diagnostics', connectUrl: '/connect', returnTo, organizationId: '6'}},
            getElementById: id => ({metaSignupButton: button, metaSignupStatus: status, metaSignupName: nameInput})[id],
            querySelector: () => ({content: 'csrf-token'})
        },
        window: {
            addEventListener: (_, handler) => { handlers.message = handler; },
            location: {assign: url => { handlers.redirect = url; }},
            FB: {
                init: () => {},
                login: (callback, options) => { loginCallback = callback; loginOptions = options; }
            }
        },
        fetch: async (url, options) => {
            contexts.push(options.headers['X-Organization-ID']);
            if (url === '/configuration') return {ok: true, json: async () => ({
                app_id: '1', configuration_id: '2', graph_version: 'v23.0', onboarding_token: 'nonce'
            })};
            if (url === '/diagnostics') {
                diagnostics.push(JSON.parse(options.body));
                return {ok: true, json: async () => ({})};
            }
            requests.push(JSON.parse(options.body));
            return {ok: true, json: async () => ({message: 'Conectado', redirect_url: '/done'})};
        },
        setTimeout: () => 1,
        clearTimeout: () => {}
    };
    vm.runInNewContext(source, context);
    return {
        button, status, nameInput, handlers, requests, diagnostics, contexts,
        click: () => handlers.click(),
        login: response => loginCallback(response),
        options: () => loginOptions,
        message: (event, data) => handlers.message({origin: 'https://www.facebook.com', data: {
            type: 'WA_EMBEDDED_SIGNUP', event, data
        }})
    };
}

const flush = () => new Promise(resolve => setImmediate(resolve));

test('Meta configuration diagnostics and consent carry the tenant of the rendered page', async () => {
    const ui = setup();
    await ui.click();
    ui.login({authResponse: {code: 'private-code'}});
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200'});
    await flush();
    assert.ok(ui.contexts.length >= 3);
    assert.equal(ui.contexts.every(context => context === '6'), true);
});

test('internal name is trimmed and captured before signup without reaching Meta or diagnostics', async () => {
    const ui = setup('', '  Comercial São Paulo  ');
    await ui.click();
    ui.nameInput.value = 'Alterado durante a autorização';
    ui.login({authResponse: {code: 'private-code'}});
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200'});
    await flush();
    assert.equal(ui.requests[0].name, 'Comercial São Paulo');
    assert.doesNotMatch(JSON.stringify(ui.options()), /Comercial|Alterado/);
    assert.doesNotMatch(JSON.stringify(ui.diagnostics), /Comercial|Alterado/);
});

test('empty or absent name remains optional for existing clients', async () => {
    for (const name of [null, '', '   ']) {
        const ui = setup('', name);
        await ui.click();
        ui.login({authResponse: {code: 'private-code'}});
        ui.message('FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', {waba_id: '100'});
        await flush();
        assert.equal(ui.requests[0].name, null);
    }
});

test('invalid name does not open signup and a corrected attempt can proceed', async () => {
    const ui = setup('', 'a'.repeat(256));
    await ui.click();
    assert.equal(ui.options(), undefined);
    assert.equal(ui.diagnostics.length, 0);
    assert.equal(ui.requests.length, 0);
    assert.equal(ui.button.disabled, false);
    ui.nameInput.value = 'Suporte';
    await ui.click();
    ui.login({authResponse: {code: 'private-code'}});
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200'});
    await flush();
    assert.equal(ui.requests[0].name, 'Suporte');
});

test('FINISH waits for authorization code and submits Cloud API once', async () => {
    const ui = setup();
    await ui.click();
    assert.equal(ui.options().extras.version, 'v4');
    assert.equal(ui.options().auth_type, 'rerequest');
    assert.equal(ui.options().extras.featureType, 'whatsapp_business_app_onboarding');
    assert.equal(ui.options().extras.sessionInfoVersion, '3');
    ui.login({status: 'unknown', authResponse: null});
    assert.equal(ui.button.disabled, true);
    assert.equal(ui.requests.length, 0);
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200'});
    assert.equal(ui.requests.length, 0);
    ui.login({authResponse: {code: 'private-code'}});
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200'});
    await flush();
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.requests[0].connection_mode, 'cloud_api');
    assert.equal(ui.requests[0].phone_number_id, '200');
    assert.equal(ui.handlers.redirect, '/done');
});

test('Coexistence accepts missing phone ID and either callback order', async () => {
    const ui = setup('onboarding');
    await ui.click();
    ui.login({authResponse: {code: 'private-code'}});
    ui.message('FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', {waba_id: '100'});
    await flush();
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.requests[0].connection_mode, 'coexistence');
    assert.equal(ui.requests[0].phone_number_id, null);
    assert.equal(ui.requests[0].return_to, 'onboarding');
});

test('CANCEL and ERROR end the active attempt separately', async () => {
    for (const event of ['CANCEL', 'ERROR']) {
        const ui = setup();
        await ui.click();
        ui.message(event, {});
        ui.login({authResponse: {code: 'private-code'}});
        assert.equal(ui.requests.length, 0);
        assert.equal(ui.button.disabled, false);
        assert.match(ui.status.textContent, event === 'CANCEL' ? /cancelada/ : /erro/);
    }
});

test('script contains no diagnostic logging of authorization material', () => {
    assert.doesNotMatch(source, /console\.|Log::|localStorage/);
});

test('diagnostics record only callback state and embedded event presence', async () => {
    const ui = setup();
    await ui.click();
    ui.login({status: 'unknown', authResponse: null});
    ui.message('FINISH', {waba_id: '100', phone_number_id: '200', access_token: 'must-not-leak'});
    await flush();

    assert.deepEqual(
        ui.diagnostics.map(item => item.stage),
        ['signup_started', 'oauth_callback', 'embedded_signup_event']
    );
    assert.equal(ui.diagnostics[1].oauth_status, 'unknown');
    assert.equal(ui.diagnostics[1].has_auth_response, false);
    assert.equal(ui.diagnostics[1].has_code, false);
    assert.equal(ui.diagnostics[2].has_waba_id, true);
    assert.equal(ui.diagnostics[2].has_phone_number_id, true);
    assert.doesNotMatch(JSON.stringify(ui.diagnostics), /must-not-leak|private-code|access_token/);
});
