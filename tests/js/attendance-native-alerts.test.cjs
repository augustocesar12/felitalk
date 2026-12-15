const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const blade = readFileSync(join(__dirname, '../../resources/views/layouts/partials/header.blade.php'), 'utf8');
const source = blade.slice(blade.indexOf('                function canPresentAttendance('), blade.indexOf('                async function pollNotifications()'));

function fixture({ permission = 'granted', secure = true, browser = true, visual = true, sound = true, fails = false, audioState = 'running', visibility = 'visible' } = {}) {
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
    const routines = new Function('window', 'Notification', 'preferences', 'hint', 'showPortalToast', 'playAlert', 'claimNotificationId', 'audioContext', 'document', 'enqueueAttendanceSound',
        source + '\nreturn { showNativeNotification, showBrowserNotifications };')(
        window, Notification, preferences, hint, (...args) => toasts.push(args), () => plays++, async () => { claims++; return true; }, { state: audioState }, { visibilityState: visibility }, async () => { if (audioState === 'running') plays++; });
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
    assert.equal(f.notices[0].options.silent, true);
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

test('hidden tab queues sound independently without claiming visual delivery', async () => {
    const f = fixture({ browser: false, audioState: 'suspended', visibility: 'hidden' });
    assert.equal((await f.showBrowserNotifications([event])).deferred, false);
    assert.equal(f.claims(), 0);
    assert.equal(f.plays(), 0);
    assert.equal(f.toasts.length, 0);
});
test('three original tones have bounded gain and volume is adjustable', () => {
    const source = blade.slice(blade.indexOf('                function soundVolume()'), blade.indexOf('                const savePreferences'))
        + blade.slice(blade.indexOf('                function playAlert('), blade.indexOf('                if (visual) visual.onchange'));
    const starts = [], levels = [];
    const audioContext = { state: 'running', currentTime: 10, destination: {},
        createOscillator: () => ({ frequency: {}, connect() {}, start(t) { starts.push([this.frequency.value, t]); }, stop() {} }),
        createGain: () => ({ gain: { setValueAtTime() {}, linearRampToValueAtTime(v) { levels.push(v); }, exponentialRampToValueAtTime() {} }, connect() {} }),
    };
    const preferences = { volume: 65 };
    const play = new Function('audioContext', 'preferences', 'hint', 'let soundBusyUntil = -Infinity;\n' + source + '\nreturn playAlert;')(audioContext, preferences, {});
    assert.equal(play(), true);
    assert.deepEqual(starts.map(x => x[0]), [523.25,659.25,783.99,659.25,1046.50]);
    assert.ok(levels.every(x => x > 0.035 && x <= 0.32));
    play();
    assert.equal(starts.length, 5);
    audioContext.currentTime += 2;
    preferences.tone = 'suave';
    preferences.volume = 100;
    play();
    assert.equal(starts.length, 7);
    assert.ok(levels.includes(0.32));
    audioContext.currentTime += 2;
    preferences.tone = 'pulso';
    play();
    assert.equal(starts.length, 11);
});
test('delayed preview schedules even when audio resume is pending', () => {
    const handler = blade.slice(blade.indexOf('                if (testAlerts) testAlerts.onclick = () => {'), blade.indexOf("                document.addEventListener('pointerdown'"));
    let scheduled = 0;
    const testAlerts = {}, hint = {};
    new Function('testAlerts','preferences','unlockAudio','hint','window','let previewTimer = null;\n' + handler + '\ntestAlerts.onclick();')(
        testAlerts, { sound: true }, () => new Promise(() => {}), hint, { setTimeout(fn, delay) { scheduled = delay; return 1; } });
    assert.equal(scheduled, 5000);
    assert.equal(testAlerts.disabled, true);
});

test('global polling remains active without preference controls', () => {
    const script = blade.match(/<script>\s*([\s\S]*?)<\/script>/)[1]
        .replace(/@json\(auth\(\)->user\(\)->organization_id \. ':' \. auth\(\)->id\(\)\)/, "'1:1'")
        .replace('@json($browserNotificationTest)', 'null');
    const document = { getElementById: id => id === 'portalNotificationsList' ? { dataset: { pollUrl: '/notifications/poll' } } : null, addEventListener() {} };
    const window = { isSecureContext: true, location: { origin: 'https://example.test' }, addEventListener() {}, setInterval() {} };
    const storage = { getItem: () => null };
    let polls = 0;
    class FakeUrl { constructor() { this.searchParams = { set() {} }; } toString() { return '/notifications/poll'; } }
    new Function('document', 'window', 'localStorage', 'sessionStorage', 'fetch', 'URL', script)(document, window, storage, storage, () => { polls++; return new Promise(() => {}); }, FakeUrl);
    assert.equal(polls, 1);
});

function attentionFixture({ screen = true, visible = true, focused = true, shared = new Map(), running = true } = {}) {
    const source = blade.slice(blade.indexOf('                const attentionKey ='), blade.indexOf('                function canPresentAttendance()'));
    const document = { getElementById: () => ({ dataset: { attendanceScreen: screen ? '1' : '0' } }),
        visibilityState: visible ? 'visible' : 'hidden', hasFocus: () => focused };
    const localStorage = { getItem: key => shared.get(key) ?? null, setItem: (key, value) => shared.set(key, value), removeItem: key => shared.delete(key) };
    const audioContext = { state: running ? 'running' : 'suspended' };
    const preferences = { sound: true };
    let plays = 0;
    const routines = new Function('accountScope','document','localStorage','audioContext','preferences','playAlert','soundStatus','navigator',
        source + '\nreturn { publishAttention, isAttendanceInFocus, enqueueAttendanceSound, flushSoundQueue };')(
        '1:1', document, localStorage, audioContext, preferences, () => { plays++; return true; }, {}, {});
    return { ...routines, audioContext, document, plays: () => plays, setFocus: value => { focused = value; } };
}

test('focused attendance silences new events, including those polled by another tab', async () => {
    const shared = new Map();
    const central = attentionFixture({ shared });
    const hidden = attentionFixture({ shared, screen: false, focused: false, visible: false });
    central.publishAttention();
    assert.equal(hidden.isAttendanceInFocus(), true);
    await hidden.enqueueAttendanceSound({ id: '1' });
    assert.equal(hidden.plays(), 0);
    central.setFocus(false);
    central.publishAttention(true);
    await hidden.enqueueAttendanceSound({ id: '1' });
    assert.equal(hidden.plays(), 0); // no late replay of intentionally muted event
    await hidden.enqueueAttendanceSound({ id: '2' });
    await hidden.enqueueAttendanceSound({ id: '3' });
    assert.equal(hidden.plays(), 2);
});

test('dashboard in focus plays, and minimized or unfocused attendance also plays', async () => {
    for (const options of [{ screen: false }, { visible: false }, { focused: false }]) {
        const f = attentionFixture(options);
        await f.enqueueAttendanceSound({ id: '1' });
        await f.enqueueAttendanceSound({ id: '2' });
        await f.enqueueAttendanceSound({ id: '2' });
        assert.equal(f.plays(), 2);
    }
});

test('suspended audio does not consume a sound acknowledgement and retries after unlock', async () => {
    const f = attentionFixture({ screen: false, running: false });
    await f.enqueueAttendanceSound({ id: '1' });
    assert.equal(f.plays(), 0);
    f.audioContext.state = 'running';
    await f.flushSoundQueue();
    await f.enqueueAttendanceSound({ id: '1' });
    await f.enqueueAttendanceSound({ id: '2' });
    assert.equal(f.plays(), 2);
});

test('popup claim and sound claim are independent', async () => {
    const shared = new Map([['erpro.portalNotificationsShownIds:1:1', JSON.stringify(['1'])]]);
    const f = attentionFixture({ shared, screen: false });
    await f.enqueueAttendanceSound({ id: '1' });
    assert.equal(f.plays(), 1);
    const other = attentionFixture({ shared, screen: false });
    await other.enqueueAttendanceSound({ id: '1' });
    assert.equal(other.plays(), 0);
});
