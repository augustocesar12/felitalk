const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');

const workflow = JSON.parse(fs.readFileSync(path.join(__dirname, '../../docs/n8n/FeliTalk_Agendamentos_Candidate_1.9.8_Audio.json'), 'utf8'));
const code = workflow.nodes.find(node => node.name === 'Normalize Message').parameters.jsCode;
const normalize = new Function('$json', '$execution', code);
const received = { id: 'event-1', version: 1, event: 'message.received', tenant_id: '6', occurred_at: '2026-12-04T13:00:00Z', data: { id: 42, conversation_id: 3, direction: 'inbound', status: 'received', message_type: 'text', body: 'Agendar' } };
function run(body, hmacValid = true) {
    return normalize({ body, felitalk: { hmacValid } }, { id: 'test' }).json;
}

test('text remains compatible and raw audio does not qualify', () => {
    assert.equal(run(received).eligible, true);
    assert.equal(run({ ...received, data: { ...received.data, message_type: 'audio' } }).eligible, false);
});

test('only authenticated completed audio projection uses the original message identity and time', () => {
    const event = { ...received, event: 'message.transcribed', data: { ...received.data, message_type: 'audio', semantic_source: 'audio_transcription', message_occurred_at: '2026-12-04T12:59:00Z' } };
    const result = run(event);
    assert.equal(result.eligible, true);
    assert.equal(result.message_id, 42);
    assert.equal(result.occurred_at, event.data.message_occurred_at);
    assert.equal(run(event, false).eligible, false);
    assert.equal(run({ ...event, data: { ...event.data, body: '' } }).eligible, false);
    assert.equal(run({ ...event, data: { ...event.data, semantic_source: null } }).eligible, false);
    assert.equal(workflow.active, false);
    assert.match(workflow.nodes.find(node => node.name === 'Configuration').parameters.jsCode, /enable_operational_bridge:false/);
});
