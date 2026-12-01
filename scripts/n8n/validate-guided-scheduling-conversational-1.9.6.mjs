import assert from 'node:assert/strict';
import fs from 'node:fs';

const [candidatePath, sourcePath] = process.argv.slice(2);
if (!candidatePath || !sourcePath) throw new Error('candidate and source paths are required');
const candidate = JSON.parse(fs.readFileSync(candidatePath, 'utf8'));
const source = JSON.parse(fs.readFileSync(sourcePath, 'utf8'));
const byName = new Map(candidate.nodes.map((node) => [node.name, node]));
assert.equal(candidate.name, 'FeliTalk | Agendamentos | Candidate 1.9.6 Conversational V2');
assert.equal(candidate.active, false);
assert.equal(candidate.nodes.length, source.nodes.length);
assert.equal(byName.get('Webhook').parameters.path, 'felitalk-guided-scheduling-1-9-6-conversational');
assert.match(byName.get('Configuration').parameters.jsCode, /enable_operational_bridge:false/);
assert.match(byName.get('Temporal Parser').parameters.jsCode, /temporal_alternatives/);
assert.match(byName.get('Temporal Parser').parameters.jsCode, /date_alternative/);
assert.match(byName.get('Operational Guided Turn').parameters.jsonBody, /interpretation/);

const credentials = (workflow) => Object.fromEntries(workflow.nodes.filter((node) => node.credentials).map((node) => [node.name, node.credentials]));
assert.deepEqual(credentials(candidate), credentials(source));
const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
for (const codeNode of candidate.nodes.filter((node) => node.type === 'n8n-nodes-base.code')) new AsyncFunction(codeNode.parameters.jsCode);
console.log(JSON.stringify({ valid: true, active: candidate.active, nodes: candidate.nodes.length }));
