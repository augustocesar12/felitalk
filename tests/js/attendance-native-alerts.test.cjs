const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const blade = readFileSync(join(__dirname, '../../resources/views/layouts/partials/header.blade.php'), 'utf8');
const source = blade.slice(blade.indexOf('                function showNativeNotification('), blade.indexOf('                async function pollNotifications()'));

function fixture({ permission = 'granted', secure = true, browser = true, visual = true, sound = true, fails = false } = {}) {
    const notices = [], toasts = [], hint = {};
    let plays = 0, claims = 0;
    class Notification {
        static permission = permission;
        constructor(title, options) {
            if (fails) throw new Error('unsupported');
            notices.push({ title, options, instance: this });
        }
        close() {}
    }
    const preferences = { browser, visual, sound };
    const window = { isSecureContext: secure, Notification, focus() {} };
    const routines = new Function('window', 'Notification', 'preferences', 'hint', 'showPortalToast', 'playAlert', 'claimNotificationId',
        source + '\nreturn { showNativeNotification, showBrowserNotifications };')(
        window, Notification, preferences, hint, (...args) => toasts.push(args), () => plays++, async () => { claims++; return true; });
    return { ...routines, notices, toasts, hint, preferences, plays: () => plays, claims: () => claims };
}

const event = { id: 'message-1', category: 'mensagem', title: 'Nova mensagem', message: 'conteúdo privado' };

test('native permission is not persistent opt-in; explicit diagnostic remains available', async () => {
    const f = fixture({ browser: false });
    await f.showBrowserNotifications([event]);
    assert.equal(f.notices.length, 0);
    assert.equal(f.showNativeNotification({ ...event, preview: true }, true, true), true);
    assert.equal(f.preferences.browser, false);
    assert.equal(f.notices[0].options.body, 'Este é um teste de notificação.');
});

test('attendance notification uses generic body and independent sound', async () => {
    const f = fixture();
    assert.equal((await f.showBrowserNotifications([event])).nativeStarted, true);
    assert.equal(f.plays(), 1);
    assert.equal(f.notices[0].options.body, 'Abra o FeliTalk para consultar.');
    assert.equal(f.claims(), 1);
});

test('constructor failure falls back to visual and does not interrupt the batch', async () => {
    const f = fixture({ fails: true });
    assert.equal((await f.showBrowserNotifications([event, { ...event, id: 'message-2' }])).nativeStarted, false);
    assert.equal(f.toasts.length, 2);
    assert.equal(f.plays(), 2);
});

test('permission denied and insecure context do not create native notifications', async () => {
    for (const options of [{ permission: 'denied' }, { secure: false }]) {
        const f = fixture(options);
        assert.equal((await f.showBrowserNotifications([event])).nativeStarted, false);
        assert.equal(f.notices.length, 0);
        assert.equal(f.toasts.length, 1);
    }
});

test('async browser errors retain visual fallback; preview bypasses real-event dedup', async () => {
    const f = fixture();
    await f.showBrowserNotifications([event]);
    f.notices[0].instance.onerror();
    assert.equal(f.toasts.length, 1);
    await f.showBrowserNotifications([{ ...event, preview: true }]);
    assert.equal(f.claims(), 1);
});
