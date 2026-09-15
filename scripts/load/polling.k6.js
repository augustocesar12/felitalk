// Run only after explicit authorization of the target and synthetic accounts.
// Credentials are read from an untracked local file; never printed.
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const base = (__ENV.BASE_URL || '').replace(/\/$/, '');
if (!base || __ENV.AUTHORIZED_TARGET !== base) throw new Error('Set AUTHORIZED_TARGET to the explicitly authorized BASE_URL.');
const sessions = JSON.parse(open(__ENV.SESSIONS_FILE));
if (sessions.length < 200) throw new Error('Provide 200 distinct synthetic operator sessions.');
const errors = new Counter('polling_errors');
const bytes = new Trend('polling_response_bytes');
export const options = {
    scenarios: Object.fromEntries([10, 25, 50, 100, 200].map((vus, i) => ['operators_' + vus, {
        executor: 'constant-vus', vus, duration: '60s', startTime: `${i * 75}s`, gracefulStop: '10s',
        tags: { operators: String(vus) },
    }])),
    summaryTrendStats: ['avg', 'min', 'med', 'p(95)', 'p(99)', 'max'],
};
let cursor = null;
let afterId = null;
let failures = 0;
let full = true;
let watchVersions = {};
function get(path, session) {
    const response = http.get(base + path, { redirects: 0, timeout: '10s',
        headers: { Cookie: session.cookie, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    bytes.add(response.body?.length || 0);
    if (!check(response, { 'JSON 200': r => r.status === 200 && (r.headers['Content-Type'] || '').includes('application/json') })) {
        errors.add(1);
        throw new Error('request failed');
    }
    return response.json();
}
export default function () {
    const session = sessions[(__VU - 1) % sessions.length];
    cursor ??= session.cursor || 0;
    afterId ??= session.after_id || 0;
    try {
        let data = get(`/conversations/sync?cursor=${cursor}${full ? '&full_sync=1' : ''}`, session);
        if (data.requires_full_sync) {
            full = true;
            data = get('/conversations/sync?full_sync=1', session);
        }
        cursor = data.cursor;
        full = false;
        // Browser serializes inbox and active-chat requests. Omit conversation_id
        // to measure inbox-only; include it to measure the real open-chat profile.
        if (session.conversation_id) {
            const watchedIds = Object.keys(watchVersions).slice(-50);
            const messages = get(`/conversations/${session.conversation_id}/messages/latest?after_id=${afterId}&watch_ids=${watchedIds.join(',')}&watch_versions=${encodeURIComponent(JSON.stringify(watchVersions))}`, session);
            afterId = messages.last_message_id;
            for (const message of [...(messages.messages || []), ...(messages.watched_messages || [])]) {
                watchVersions[message.id] = { status: message.status, updated_at: message.updated_at };
            }
            watchVersions = Object.fromEntries(Object.entries(watchVersions).slice(-50));
        }
        failures = 0;
        if (data.has_more) return;
    } catch (_) {
        failures = Math.min(failures + 1, 4);
    }
    sleep(Math.min(2 * (2 ** failures), 15));
}
