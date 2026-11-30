import assert from 'node:assert/strict';
import fs from 'node:fs';

const [candidatePath, sourcePath] = process.argv.slice(2);
if (!candidatePath || !sourcePath) {
  throw new Error('Usage: node validate-guided-scheduling-shadow-1.9.4.1.mjs <candidate.json> <source.json>');
}

const candidate = JSON.parse(fs.readFileSync(candidatePath, 'utf8'));
const source = JSON.parse(fs.readFileSync(sourcePath, 'utf8'));
const byName = new Map(candidate.nodes.map((node) => [node.name, node]));
assert.equal(candidate.name, 'FeliTalk | Agendamentos | Candidate 1.9.4.1 Shadow');
assert.equal(candidate.active, false);
assert.equal(candidate.id, undefined);
assert.equal(candidate.versionId, undefined);
assert.equal(candidate.nodes.length, 27);
assert.equal(new Set(candidate.nodes.map((node) => node.id)).size, 27);
assert.equal(byName.get('Webhook').parameters.path, 'felitalk-guided-scheduling-1-9-4-1-shadow');
assert.equal(byName.get('Webhook').parameters.options.rawBody, true);

const configCode = byName.get('Configuration').parameters.jsCode;
assert.match(configCode, /enable_ai_shadow:false/);
assert.match(configCode, /enable_backend_context:false/);
assert.match(configCode, /enable_structured_backend:false/);
const hmacCode = byName.get('Verify HMAC').parameters.jsCode;
assert.match(hmacCode, /difference \|=/);
assert.match(hmacCode, /signatureVersion !== 'v1'/);

const context = byName.get('Future Context API');
assert.match(context.parameters.url, /guided-scheduling\/conversations/);
assert.equal(context.parameters.authentication, 'genericCredentialType');
const structured = byName.get('Future Structured API');
assert.equal(structured.parameters.url, 'https://atendimento.felitalk.com.br/api/v1/integrations/guided-scheduling/interpretations');
assert.equal(structured.parameters.method, 'POST');
assert.ok(structured.parameters.headerParameters.parameters.some((header) =>
  header.name === 'Idempotency-Key' && header.value.includes('event_id')));

const credentials = (workflow) => Object.fromEntries(workflow.nodes
  .filter((node) => node.credentials)
  .map((node) => [node.name, node.credentials]));
assert.deepEqual(credentials(candidate), credentials(source));

const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
for (const codeNode of candidate.nodes.filter((node) => node.type === 'n8n-nodes-base.code')) {
  new AsyncFunction(codeNode.parameters.jsCode);
}

console.log(JSON.stringify({
  valid: true,
  name: candidate.name,
  active: candidate.active,
  nodes: candidate.nodes.length,
  flags: { ai: false, context: false, structured_backend: false },
  credentials: Object.keys(credentials(candidate)),
}));
