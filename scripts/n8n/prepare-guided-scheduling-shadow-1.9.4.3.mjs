import fs from 'node:fs';
import path from 'node:path';

const [inputPath, outputPath] = process.argv.slice(2);
if (!inputPath || !outputPath) {
  throw new Error('Usage: node prepare-guided-scheduling-shadow-1.9.4.3.mjs <input.json> <output.json>');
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

workflow.name = 'FeliTalk | Agendamentos | Candidate 1.9.4.3 Shadow';
workflow.active = false;
delete workflow.id;
delete workflow.versionId;
delete workflow.shared;
delete workflow.tags;
if (workflow.meta) delete workflow.meta.instanceId;

node('Webhook').parameters.path = 'felitalk-guided-scheduling-1-9-4-3-shadow';
node('README - Shadow').parameters.content = `## Candidate 1.9.4.3 — HOMOLOGAÇÃO
Novo caminho isolado. Não redirecione o receptor de produção.
O motor atual continua responsável pelas respostas. Este candidato somente interpreta e valida o contrato estruturado.
Configuration: IA e contratos backend ficam false por padrão. Ative as três flags somente na organização piloto autorizada.
O backend diferencia autorização operacional de autorização shadow: nenhuma mensagem, reserva ou contexto operacional é alterado.`;

node('Validate Context').parameters.jsCode = `const base=$('Configuration').item.json, b=$json.body;
if (Number($json.statusCode)!==200 || !b || b.schema_version!==1 || Number(b.organization_id)!==base.organization_id || Number(b.conversation_id)!==base.conversation_id || !Number.isSafeInteger(b.context_version) || b.context_version<0 || !['idle','home','service','professional','date','slot','confirm','resume'].includes(b.stage) || typeof b.automation_allowed!=='boolean' || typeof b.shadow_interpretation_allowed!=='boolean') throw new Error('Context API unavailable or incompatible; no shadow call');
try {new Intl.DateTimeFormat('en-CA',{timeZone:b.timezone}).format(new Date());} catch {throw new Error('Invalid timezone');}
if(typeof b.timezone!=='string'||!b.timezone) throw new Error('Missing timezone');
const pick=k=>typeof b[k]==='string'?b[k].slice(0,250):null;
return {json:{...base,context_verified:true,context:{stage:b.stage,context_version:b.context_version,timezone:b.timezone,automation_allowed:b.automation_allowed,automation_block_reason:pick('automation_block_reason'),shadow_interpretation_allowed:b.shadow_interpretation_allowed,shadow_block_reason:pick('shadow_block_reason'),service:pick('service'),professional:pick('professional'),requested_date:pick('requested_date'),requested_period:pick('requested_period'),pending_offer_id:pick('pending_offer_id')}}};`;

const aiCondition = node('AI Enabled?').parameters.conditions.conditions[0];
aiCondition.leftValue = '={{ $json.config.enable_ai_shadow === true && ($json.synthetic === true || ($json.context_verified === true && $json.context.shadow_interpretation_allowed === true)) && !($json.interpretation.confirmation_candidate || $json.interpretation.entities.option_index !== null || $json.interpretation.intent === "human") }}';

node('Prepare Contract').parameters.jsCode = `const c=$json.context;const i=$json.interpretation;const submitShadowContract=$json.synthetic===false&&$json.eligible===true&&$json.config.enable_backend_context===true&&$json.config.enable_structured_backend===true&&$json.context_verified===true&&c?.shadow_interpretation_allowed===true;
return {json:{...$json,submit_shadow_contract:submitShadowContract,contract:{schema_version:1,event_id:$json.event_id,organization_id:$json.organization_id,conversation_id:$json.conversation_id,message_id:$json.message_id,execution_id:$json.execution_id,expected_context_version:$json.context_verified?c.context_version:null,interpretation:i}}};`;
node('Backend Contract Enabled?').parameters.conditions.conditions[0].leftValue = '={{ $json.submit_shadow_contract === true }}';
node('Shadow Result').parameters.jsCode = `const blocked=$json.context_verified&&$json.context?.shadow_interpretation_allowed!==true;return {json:{accepted:true,processed:false,outcome:'shadow_only',reason:$json.synthetic?'synthetic_fixture':blocked?($json.context?.shadow_block_reason??'shadow_interpretation_not_allowed'):'backend_contract_disabled',event_id:$json.event_id,organization_id:$json.organization_id,conversation_id:$json.conversation_id,message_id:$json.message_id,ai_status:$json.ai_status??'not_called',context_verified:$json.context_verified,interpretation:$json.interpretation,contract_preview:$json.contract,operational_calls:0,delivery_confirmed:false}};`;

if (JSON.stringify(credentialsBefore) !== JSON.stringify(credentials(workflow))) {
  throw new Error('Credential references changed while preparing shadow candidate');
}

fs.mkdirSync(path.dirname(outputPath), { recursive: true });
fs.writeFileSync(outputPath, `${JSON.stringify(workflow, null, 2)}\n`, 'utf8');
console.log(JSON.stringify({
  outputPath,
  active: workflow.active,
  nodes: workflow.nodes.length,
  credentials: Object.keys(credentials(workflow)),
}));
