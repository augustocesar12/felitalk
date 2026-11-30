import fs from 'node:fs';
import path from 'node:path';

const [inputPath, outputPath] = process.argv.slice(2);
if (!inputPath || !outputPath) {
  throw new Error('Usage: node prepare-guided-scheduling-operational-1.9.5.mjs <input.json> <output.json>');
}

const workflow = JSON.parse(fs.readFileSync(inputPath, 'utf8'));
const node = (name) => {
  const found = workflow.nodes.find((candidate) => candidate.name === name);
  if (!found) throw new Error(`Missing required node: ${name}`);
  return found;
};
const credentials = (value) => Object.fromEntries(value.nodes
  .filter((candidate) => candidate.credentials)
  .map((candidate) => [candidate.name, candidate.credentials]));
const credentialsBefore = credentials(workflow);

workflow.name = 'FeliTalk | Agendamentos | Candidate 1.9.5 Controlled Bridge';
workflow.active = false;
delete workflow.id;
delete workflow.versionId;
delete workflow.shared;
delete workflow.tags;
if (workflow.meta) delete workflow.meta.instanceId;

node('Webhook').parameters.path = 'felitalk-guided-scheduling-1-9-5-controlled';
const configuration = node('Configuration');
configuration.parameters.jsCode = configuration.parameters.jsCode.replace(
  'minimum_ai_confidence:0.80}',
  'minimum_ai_confidence:0.80,enable_operational_bridge:false}',
);

node('README - Shadow').parameters.content = `## Candidate 1.9.5 — PONTE OPERACIONAL CONTROLADA
Novo webhook isolado, inativo e restrito à organização piloto 6.
As quatro flags permanecem false por padrão. O fluxo sempre valida contexto e contrato estruturado antes da ponte operacional.
enable_operational_bridge só pode ser habilitado após desligar o motor interno, revisar o receptor único e confirmar automation_allowed=true.
A ponte reutiliza o endpoint guiado existente, sua persistência de contexto, idempotência e o Message Governor. Não envia diretamente ao provider.`;

const structured = node('Future Structured API');
workflow.nodes.push({
  parameters: {
    conditions: {
      options: { caseSensitive: true, leftValue: '', typeValidation: 'strict', version: 3 },
      conditions: [{
        id: 'a77a9c21-b5fc-4f72-9e7f-4d68d407e214',
        leftValue: '={{ $json.accepted === true && $json.outcome === "shadow_validated" && $("Prepare Contract").item.json.synthetic === false && $("Prepare Contract").item.json.eligible === true && $("Prepare Contract").item.json.config.enable_operational_bridge === true && $("Prepare Contract").item.json.context_verified === true && $("Prepare Contract").item.json.context.automation_allowed === true }}',
        rightValue: '',
        operator: { type: 'boolean', operation: 'true', singleValue: true },
      }],
      combinator: 'and',
    },
    options: {},
  },
  type: 'n8n-nodes-base.if',
  typeVersion: 2.3,
  position: [13168, 1360],
  id: '6c460a7d-34d8-45f4-a0e4-452e1ed600b8',
  name: 'Operational Bridge Enabled?',
});
workflow.nodes.push({
  parameters: {
    method: 'POST',
    url: 'https://atendimento.felitalk.com.br/api/v1/integrations/guided-scheduling/events',
    authentication: 'genericCredentialType',
    genericAuthType: 'httpBearerAuth',
    sendHeaders: true,
    headerParameters: { parameters: [
      { name: 'X-Client-Id', value: structured.parameters.headerParameters.parameters.find((header) => header.name === 'X-Client-Id').value },
      { name: 'Idempotency-Key', value: '={{ $("Prepare Contract").item.json.event_id }}' },
    ] },
    sendBody: true,
    specifyBody: 'json',
    jsonBody: '={{ JSON.stringify({ conversation_id: $("Prepare Contract").item.json.conversation_id, message_id: $("Prepare Contract").item.json.message_id, event_id: $("Prepare Contract").item.json.event_id, organization_id: $("Prepare Contract").item.json.organization_id, execution_id: $("Prepare Contract").item.json.execution_id }) }}',
    options: {
      response: { response: { fullResponse: true, neverError: true, responseFormat: 'json' } },
      timeout: 10000,
    },
  },
  type: 'n8n-nodes-base.httpRequest',
  typeVersion: 4.5,
  position: [13392, 1264],
  id: '124be560-eec2-4358-88b0-30d29cf616af',
  name: 'Operational Guided Turn',
  credentials: structured.credentials,
});
workflow.nodes.push({
  parameters: {
    mode: 'runOnceForEachItem',
    jsCode: `const base=$('Prepare Contract').item.json;const code=Number($json.statusCode);const b=$json.body;
if(!Number.isInteger(code)||code===408||code===429||code>=500)return {json:{accepted:false,processed:false,outcome:'operational_unknown',reason:'requires_reconciliation',http_status:code||null,event_id:base.event_id,organization_id:base.organization_id,conversation_id:base.conversation_id,message_id:base.message_id,stage:null,reply_message_id:null,operational_calls:1,delivery_confirmed:false}};
const accepted=code>=200&&code<300;if(accepted&&(!b||typeof b.processed!=='boolean'||typeof b.status!=='string'))throw new Error('Incompatible operational backend response');
return {json:{accepted,processed:accepted&&b.processed===true,outcome:accepted?b.status:'http_error',reason:b?.block_reason??b?.reason??null,http_status:code,event_id:base.event_id,organization_id:base.organization_id,conversation_id:base.conversation_id,message_id:base.message_id,stage:b?.stage??null,reply_message_id:b?.reply_message_id??null,operational_calls:1,delivery_confirmed:false}};`,
  },
  type: 'n8n-nodes-base.code',
  typeVersion: 2,
  position: [13616, 1264],
  id: 'aa1bb4d7-8e31-428a-a57d-952e0dc8920e',
  name: 'Normalize Operational Result',
});

workflow.connections['Normalize Structured Result'] = { main: [[{
  node: 'Operational Bridge Enabled?', type: 'main', index: 0,
}]] };
workflow.connections['Operational Bridge Enabled?'] = { main: [
  [{ node: 'Operational Guided Turn', type: 'main', index: 0 }],
  [],
] };
workflow.connections['Operational Guided Turn'] = { main: [[{
  node: 'Normalize Operational Result', type: 'main', index: 0,
}]] };

if (JSON.stringify(credentialsBefore) !== JSON.stringify(Object.fromEntries(
  workflow.nodes.filter((candidate) => candidate.credentials && candidate.name !== 'Operational Guided Turn')
    .map((candidate) => [candidate.name, candidate.credentials]),
))) {
  throw new Error('Existing credential references changed while preparing the controlled bridge');
}
if (JSON.stringify(node('Operational Guided Turn').credentials) !== JSON.stringify(structured.credentials)) {
  throw new Error('Operational bridge did not reuse the approved bearer credential');
}

fs.mkdirSync(path.dirname(outputPath), { recursive: true });
fs.writeFileSync(outputPath, `${JSON.stringify(workflow, null, 2)}\n`, 'utf8');
console.log(JSON.stringify({ outputPath, active: workflow.active, nodes: workflow.nodes.length }));
