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
