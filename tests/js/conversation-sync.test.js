import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';
import assert from 'node:assert/strict';

function fixture() {
    const timers = [];
    const requests = [];
    function Deferred() {
        const callbacks = { done: [], fail: [], always: [] };
        let settled = null;
        const obj = {
            resolve(...args) { settled = ['done', args]; callbacks.done.forEach(fn => fn(...args)); callbacks.always.forEach(fn => fn()); },
            reject(...args) { settled = ['fail', args]; callbacks.fail.forEach(fn => fn(...args)); callbacks.always.forEach(fn => fn()); },
            promise() { return obj; },
        };
        for (const type of Object.keys(callbacks)) obj[type] = fn => {
            callbacks[type].push(fn);
            if (settled && (type === settled[0] || type === 'always')) fn(...settled[1]);
            return obj;
        };
        return obj;
    }
    const context = { document: { hidden: false }, navigator: { onLine: true },
        window: { setTimeout: fn => timers.push(fn) },
        jQuery: { Deferred, ajax: options => { const request = Deferred(); requests.push({ request, options }); return request; } },
    };
    vm.runInNewContext(readFileSync('public/js/conversation-sync.js', 'utf8'), context);
    return { context, requests, flush: () => { while (timers.length) timers.shift()(); } };
}

test('inbox and chat serialize; pending starts immediately after completion', () => {
    const { context, requests, flush } = fixture();
    context.window.FeliTalkSync.ajax({ url: '/feed' });
    context.window.FeliTalkSync.ajax({ url: '/messages' });
    flush();
    assert.equal(requests.length, 1);
    requests[0].request.resolve({});
    assert.equal(requests.length, 2);
    assert.equal(requests[1].options.url, '/messages');
});

test('offline and hidden tabs issue no network requests', () => {
    for (const flag of ['offline', 'hidden']) {
        const { context, requests, flush } = fixture();
        if (flag === 'offline') context.navigator.onLine = false;
        else context.document.hidden = true;
        let paused = false;
        context.window.FeliTalkSync.ajax({}).fail((_, status) => { paused = status === 'paused'; });
        flush();
        assert.equal(requests.length, 0);
        assert.equal(paused, true);
    }
});

test('network failure releases the shared lock', () => {
    const { context, requests, flush } = fixture();
    context.window.FeliTalkSync.ajax({});
    context.window.FeliTalkSync.ajax({});
    flush();
    requests[0].request.reject({ status: 500 });
    assert.equal(requests.length, 2);
});

test('queued calls recheck connectivity and embedded access', () => {
    const { context, requests, flush } = fixture();
    context.window.FeliTalkSync.ajax({});
    context.window.FeliTalkSync.ajax({});
    flush();
    context.window.etecEmbedEnded = true;
    requests[0].request.resolve({});
    assert.equal(requests.length, 1);
});

test('composer follows authorized close and reopen without losing the draft', () => {
    const { context } = fixture();
    const field = { disabled: true, value: 'Rascunho preservado' };
    const send = { disabled: true };
    const state = context.window.FeliTalkSync.replyControls(false, [field], [send]);
    state.update({ status: 'waiting', can_reply: true });
    assert.equal(field.disabled, false);
    assert.equal(send.disabled, false);
    assert.equal(field.value, 'Rascunho preservado');
    state.update({ status: 'closed', can_reply: false });
    assert.equal(field.disabled, true);
    assert.equal(send.disabled, true);
    state.update({ status: 'open' });
    assert.equal(field.disabled, true, 'status alone must not grant reply access');
    assert.equal(state.begin(), false);
});

test('polling cannot unlock buttons during send or override revoked permissions on completion', () => {
    const { context } = fixture();
    const field = { disabled: false, value: 'draft' };
    const button = { disabled: false };
    const state = context.window.FeliTalkSync.replyControls(true, [field], [button]);
    assert.equal(state.begin(), true);
    assert.equal(state.begin(), false, 'double submit must not begin a second send');
    state.update({ can_reply: true });
    assert.equal(button.disabled, true);
    state.update({ can_reply: false });
    state.end();
    assert.equal(field.disabled, true);
    assert.equal(button.disabled, true);
    state.update({ can_reply: true });
    context.window.etecEmbedEnded = true;
    state.update({ can_reply: true });
    assert.equal(button.disabled, true);
    assert.equal(state.begin(), false);
});

test('lifecycle actions follow close and incoming reopen without reload', () => {
    const { context } = fixture();
    const form = action => ({ dataset: { conversationAction: action }, hidden: false,
        buttons: [{ disabled: false }], querySelectorAll() { return this.buttons; } });
    const close = form('close'), reopen = form('reopen');
    const more = { dataset: { canDelete: 'false' } }, badge = { dataset: {} };
    const controls = context.window.FeliTalkSync.lifecycleControls(
        { status: 'open', can_close: true, can_reopen: false }, [close, reopen], more, badge);
    assert.equal(close.hidden, false);
    assert.equal(reopen.hidden, true);
    controls.update({ status: 'closed', can_close: false, can_reopen: true });
    assert.equal(close.hidden, true);
    assert.equal(close.buttons[0].disabled, true);
    assert.equal(reopen.hidden, false);
    assert.equal(more.hidden, true);
    assert.equal(badge.dataset.statusCode, 'closed');
    controls.update({ status: 'waiting', can_close: true, can_reopen: false });
    assert.equal(close.hidden, false);
    assert.equal(reopen.hidden, true);
    assert.equal(more.hidden, false);
    assert.equal(badge.dataset.statusCode, 'waiting');
});

test('lifecycle controls require server permission and fail closed on revoked access', () => {
    const { context } = fixture();
    const close = { dataset: { conversationAction: 'close' }, querySelectorAll: () => [] };
    const reopen = { dataset: { conversationAction: 'reopen' }, querySelectorAll: () => [] };
    const more = { dataset: { canDelete: 'true' } };
    const controls = context.window.FeliTalkSync.lifecycleControls(
        { status: 'closed', can_close: false, can_reopen: false }, [close, reopen], more, null);
    assert.equal(reopen.hidden, true);
    assert.equal(more.hidden, false);
    controls.update({ status: 'open', can_close: true, can_reopen: true });
    assert.equal(close.hidden, false);
    assert.equal(reopen.hidden, true);
    controls.update({ can_close: false, can_reopen: false });
    assert.equal(close.hidden, true);
    assert.equal(reopen.hidden, true);
    context.window.etecEmbedEnded = true;
    controls.update({ status: 'closed', can_reopen: true });
    assert.equal(reopen.hidden, true);
});
