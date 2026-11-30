import assert from 'node:assert/strict';
import fs from 'node:fs';

const [candidatePath, sourcePath] = process.argv.slice(2);
if (!candidatePath || !sourcePath) throw new Error('candidate and source paths are required');
const candidate = JSON.parse(fs.readFileSync(candidatePath, 'utf8'));
const source = JSON.parse(fs.readFileSync(sourcePath, 'utf8'));
const byName = new Map(candidate.nodes.map((node) => [node.name, node]));

assert.equal(candidate.name, 'FeliTalk | Agendamentos | Candidate 1.9.5 Controlled Bridge');
assert.equal(candidate.active, false);
assert.equal(candidate.nodes.length, source.nodes.length + 3);
assert.equal(new Set(candidate.nodes.map((node) => node.id)).size, candidate.nodes.length);
assert.equal(byName.get('Webhook').parameters.path, 'felitalk-guided-scheduling-1-9-5-controlled');
assert.match(byName.get('Configuration').parameters.jsCode, /enable_operational_bridge:false/);

const gate = byName.get('Operational Bridge Enabled?');
const gateExpression = gate.parameters.conditions.conditions[0].leftValue;
for (const required of ['shadow_validated', 'synthetic === false', 'eligible === true', 'enable_operational_bridge === true', 'context_verified === true', 'automation_allowed === true']) {
  assert.match(gateExpression, new RegExp(required.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
}
const operational = byName.get('Operational Guided Turn');
assert.equal(operational.parameters.url, 'https://atendimento.felitalk.com.br/api/v1/integrations/guided-scheduling/events');
assert.equal(operational.parameters.method, 'POST');
assert.equal(operational.parameters.options.response.response.neverError, true);
assert.match(operational.parameters.jsonBody, /conversation_id/);
assert.match(operational.parameters.jsonBody, /message_id/);
assert.ok(operational.parameters.headerParameters.parameters.some((header) => header.name === 'Idempotency-Key'));
assert.deepEqual(operational.credentials, byName.get('Future Structured API').credentials);
assert.match(byName.get('Normalize Operational Result').parameters.jsCode, /requires_reconciliation/);
assert.match(byName.get('Normalize Operational Result').parameters.jsCode, /delivery_confirmed:false/);

const sourceCredentials = Object.fromEntries(source.nodes.filter((node) => node.credentials).map((node) => [node.name, node.credentials]));
const candidateExistingCredentials = Object.fromEntries(candidate.nodes
  .filter((node) => node.credentials && node.name !== 'Operational Guided Turn')
  .map((node) => [node.name, node.credentials]));
assert.deepEqual(candidateExistingCredentials, sourceCredentials);

const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
for (const codeNode of candidate.nodes.filter((node) => node.type === 'n8n-nodes-base.code')) {
  new AsyncFunction(codeNode.parameters.jsCode);
}

console.log(JSON.stringify({ valid: true, active: candidate.active, nodes: candidate.nodes.length }));
