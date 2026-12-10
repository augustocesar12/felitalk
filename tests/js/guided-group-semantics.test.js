import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';

const workflow = JSON.parse(readFileSync(new URL('../../docs/n8n/FeliTalk_Agendamentos_Candidate_1.10.0_Group_Semantics.json', import.meta.url), 'utf8'));
const node = name => workflow.nodes.find(n => n.name === name);

test('candidate is inactive, gates disabled, and code nodes compile', () => {
    assert.equal(workflow.active, false);
    assert.match(node('Configuration').parameters.jsCode, /enable_operational_bridge:false/);
    assert.match(node('Configuration').parameters.jsCode, /enable_ai_shadow:false/);
    const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
    for (const item of workflow.nodes.filter(n => n.type === 'n8n-nodes-base.code')) new AsyncFunction(item.parameters.jsCode);
});

test('valid literal group proposal survives AI validation; hallucinated identity does not', () => {
    const base = { text: 'Quero marcar corte para mim e barba para Carlos', context: { stage: 'idle' }, config: { minimum_ai_confidence: 0.8 }, interpretation: { intent: 'scheduling', entities: { professional_preference: 'unspecified' }, ambiguities: [] } };
    const group = { schema_version: 2, requests: [{ beneficiary_query: 'mim', service_queries: ['corte'], professional_query: null, date_expression: null, period: null }, { beneficiary_query: 'Carlos', service_queries: ['barba'], professional_query: null, date_expression: null, period: null }], same_day: null, time_relationship: null };
    const ai = { intent: 'scheduling', confidence: 0.95, service_query: null, professional_query: null, professional_preference: 'unspecified', needs_clarification: false, group_semantics: group };
    const validate = new Function('$json', '$', node('Validate AI Output').parameters.jsCode);
    const run = a => validate({ output: a }, () => ({ item: { json: base } })).json;
    assert.deepEqual(run(ai).interpretation.group_semantics, group);
    const invalid = structuredClone(ai);
    invalid.group_semantics.requests[1].beneficiary_query = 'João';
    assert.equal(run(invalid).interpretation.group_semantics, undefined);
    assert.equal(run({ ...ai, confidence: 0.2 }).interpretation.group_semantics, undefined);
});
