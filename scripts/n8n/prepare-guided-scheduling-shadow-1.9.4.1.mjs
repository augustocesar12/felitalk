import fs from 'node:fs';
import path from 'node:path';

const [inputPath, outputPath] = process.argv.slice(2);
if (!inputPath || !outputPath) {
  throw new Error('Usage: node prepare-guided-scheduling-shadow-1.9.4.1.mjs <input.json> <output.json>');
}

const workflow = JSON.parse(fs.readFileSync(inputPath, 'utf8'));
const node = (name) => {
  const found = workflow.nodes.find((candidate) => candidate.name === name);
  if (!found) throw new Error(`Missing required node: ${name}`);
  return found;
};
const credentialsBefore = Object.fromEntries(workflow.nodes
  .filter((candidate) => candidate.credentials)
  .map((candidate) => [candidate.name, candidate.credentials]));

workflow.name = 'FeliTalk | Agendamentos | Candidate 1.9.4.1 Shadow';
workflow.active = false;
delete workflow.id;
delete workflow.versionId;
delete workflow.shared;
delete workflow.tags;
if (workflow.meta) delete workflow.meta.instanceId;

node('Webhook').parameters.path = 'felitalk-guided-scheduling-1-9-4-1-shadow';
const configuration = node('Configuration');
configuration.parameters.jsCode = configuration.parameters.jsCode
  .replace('enable_ai_shadow:true', 'enable_ai_shadow:false')
  .replace('enable_backend_context:true', 'enable_backend_context:false')
  .replace('enable_structured_backend:true', 'enable_structured_backend:false');

const note = node('README - Shadow');
note.parameters.content = String(note.parameters.content ?? '')
  .replaceAll('1.9.4', '1.9.4.1')
  .replace(
    'Configuration: flags false por padrão.',
    'Configuration: IA e contratos backend ficam false por padrão.',
  );

const credentialsAfter = Object.fromEntries(workflow.nodes
  .filter((candidate) => candidate.credentials)
  .map((candidate) => [candidate.name, candidate.credentials]));
if (JSON.stringify(credentialsBefore) !== JSON.stringify(credentialsAfter)) {
  throw new Error('Credential references changed while preparing shadow candidate');
}

fs.mkdirSync(path.dirname(outputPath), { recursive: true });
fs.writeFileSync(outputPath, `${JSON.stringify(workflow, null, 2)}\n`, 'utf8');
console.log(JSON.stringify({
  outputPath,
  active: workflow.active,
  nodes: workflow.nodes.length,
  credentials: Object.keys(credentialsAfter),
}));
