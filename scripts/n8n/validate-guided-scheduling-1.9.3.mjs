import assert from 'node:assert/strict';
import fs from 'node:fs';

const [candidatePath, sourcePath] = process.argv.slice(2);
if (!candidatePath) {
  throw new Error('Usage: node validate-guided-scheduling-1.9.3.mjs <candidate.json> [source.json]');
}

const workflow = JSON.parse(fs.readFileSync(candidatePath, 'utf8'));
assert.equal(workflow.name, 'FeliTalk | Agendamentos | Candidate 1.9.3');
assert.equal(workflow.active, false);
assert.equal(workflow.id, undefined);
assert.equal(workflow.versionId, undefined);
assert.equal(workflow.nodes.length, 19);

const byName = new Map(workflow.nodes.map((node) => [node.name, node]));
assert.equal(byName.size, workflow.nodes.length, 'Node names must be unique');
assert.equal(new Set(workflow.nodes.map((node) => node.id)).size, workflow.nodes.length, 'Node IDs must be unique');

const webhook = byName.get('Webhook');
assert.equal(webhook.parameters.path, 'felitalk-guided-scheduling-1-9-3-candidate');
assert.equal(webhook.parameters.responseMode, 'lastNode');
assert.equal(webhook.parameters.options.rawBody, true);
const hmacValidation = byName.get('Code in JavaScript4').parameters.jsCode;
assert.match(hmacValidation, /difference \|=/);
assert.doesNotMatch(hmacValidation, /received !== calculated/);

const credentialNodes = workflow.nodes.filter((node) => node.credentials);
assert.deepEqual(credentialNodes.map((node) => node.name).sort(), ['AI Classifier', 'Crypto', 'HTTP Request']);
if (sourcePath) {
  const source = JSON.parse(fs.readFileSync(sourcePath, 'utf8'));
  const credentials = (value) => Object.fromEntries(value.nodes
    .filter((node) => node.credentials)
    .map((node) => [node.name, node.credentials]));
  assert.deepEqual(credentials(workflow), credentials(source), 'Credential references must remain unchanged');
}

for (const [source, groups] of Object.entries(workflow.connections)) {
  assert.ok(byName.has(source), `Unknown connection source: ${source}`);
  for (const group of Object.values(groups)) {
    for (const output of group) {
      for (const connection of output) {
        assert.ok(byName.has(connection.node), `Unknown connection target: ${connection.node}`);
      }
    }
  }
}

const terminalNodes = new Set(["Call 'Felitalk | Intent | Handoff'", 'Ignored Event Result', 'Normalize Guided Result']);
for (const node of workflow.nodes) {
  const outgoing = Object.values(workflow.connections[node.name] ?? {})
    .flat(2)
    .filter(Boolean);
  assert.ok(outgoing.length > 0 || terminalNodes.has(node.name), `Unexpected unterminated node: ${node.name}`);
}
assert.equal(workflow.connections.Switch.main[1][0].node, 'Ignored Event Result');

const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
for (const node of workflow.nodes.filter((node) => node.type === 'n8n-nodes-base.code')) {
  // Compilation catches syntax regressions without invoking n8n helpers or providers.
  new AsyncFunction(node.parameters.jsCode);
}

const normalize = new Function('$json', '$execution', byName.get('Normalize Message').parameters.jsCode);
const normalized = normalize({
  felitalk: { hmacValid: true },
  body: {
    id: 'evt-1',
    event: 'message.received',
    tenant_id: 9,
    data: { id: 41, conversation_id: 7, direction: 'inbound', message_type: 'text', status: 'received', body: 'Bom dia' },
  },
}, { id: 'exec-1' }).json;
assert.equal(normalized.eligible, true);
assert.equal(normalized.organization_id, 9);
assert.equal(normalized.normalized_text, 'bom dia');

const classify = new Function('$json', byName.get('Rule Classifier').parameters.jsCode);
for (const [text, intent] of [
  ['bom dia', 'scheduling'],
  ['bom dia, tudo bem?', 'scheduling'],
  ['bom dia, queria cortar o cabelo e fazer a barba amanha de tarde', 'scheduling'],
  ['tem horario disponivel dia 20', 'scheduling'],
  ['pode ser 20/12', 'scheduling'],
  ['bom dia, preciso de suporte porque nao consigo acesso', 'support'],
  ['boa tarde, queria a segunda via do boleto', 'billing'],
  ['quero cortar o cabelo amanha de tarde', 'scheduling'],
  ['quero falar com um atendente', 'human'],
  ['preciso da segunda via do boleto', 'billing'],
  ['segundo', 'unknown'],
  ['mensagem ambigua', 'unknown'],
]) {
  assert.equal(classify({ ...normalized, normalized_text: text }).json.classification.intent, intent);
}

const request = byName.get('HTTP Request');
assert.equal(request.parameters.url, 'https://atendimento.felitalk.com.br/api/v1/integrations/guided-scheduling/events');
assert.ok(request.parameters.headerParameters.parameters.some((header) => header.name === 'Idempotency-Key' && header.value.includes('event_id')));
assert.deepEqual(request.parameters.bodyParameters.parameters.map((item) => item.name), [
  'event_id', 'organization_id', 'conversation_id', 'message_id', 'execution_id',
]);
assert.equal(request.parameters.options.timeout, 30000);
assert.equal(request.parameters.options.response.response.neverError, true);

console.log(JSON.stringify({
  valid: true,
  name: workflow.name,
  active: workflow.active,
  nodes: workflow.nodes.length,
  credentials: credentialNodes.map((node) => ({ node: node.name, types: Object.keys(node.credentials) })),
  fixtures: 12,
}));
