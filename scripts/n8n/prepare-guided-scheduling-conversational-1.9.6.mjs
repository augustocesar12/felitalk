import fs from 'node:fs';
import path from 'node:path';

const [inputPath, outputPath] = process.argv.slice(2);
if (!inputPath || !outputPath) throw new Error('input and output paths are required');
const workflow = JSON.parse(fs.readFileSync(inputPath, 'utf8'));
const node = (name) => {
  const found = workflow.nodes.find((candidate) => candidate.name === name);
  if (!found) throw new Error(`Missing node ${name}`);
  return found;
};
const credentialsBefore = Object.fromEntries(workflow.nodes.filter((item) => item.credentials).map((item) => [item.name, item.credentials]));

workflow.name = 'FeliTalk | Agendamentos | Candidate 1.9.6 Conversational V2';
workflow.active = false;
delete workflow.id;
delete workflow.versionId;
delete workflow.shared;
delete workflow.tags;
if (workflow.meta) delete workflow.meta.instanceId;
node('Webhook').parameters.path = 'felitalk-guided-scheduling-1-9-6-conversational';

const parser = node('Temporal Parser');
const marker = 'let option_index=null;';
if (!parser.parameters.jsCode.includes(marker)) throw new Error('Temporal parser marker not found');
const alternativesCode = `const temporal_alternatives=[];
if(multipleDateAlternatives){
  const segments=content.split(/\\s+ou\\s+/).slice(0,3);
  for(const segment of segments){
    let altDate=null,altExpression=null;
    const altRelative=segment.match(/\\b(depois de amanha|amanha|hoje)\\b/);
    const altWeekday=segment.match(/\\b(domingo|segunda|terca|quarta|quinta|sexta|sabado)(?:[ -]feira)?\\b/);
    const altNumeric=segment.match(/\\b(\\d{1,2})[\\/.-](\\d{1,2})(?:[\\/.-](\\d{4}))?\\b/);
    if(altRelative){altExpression=altRelative[0];altDate=altRelative[1]==='hoje'?today:altRelative[1]==='amanha'?add(today,1):add(today,2);}
    else if(altWeekday){altExpression=altWeekday[0];let delta=(weekdays[altWeekday[1]]-today.getUTCDay()+7)%7;if(delta===0)delta=7;altDate=add(today,delta);}
    else if(altNumeric){altExpression=altNumeric[0];let y=altNumeric[3]?+altNumeric[3]:today.getUTCFullYear();altDate=valid(y,+altNumeric[2],+altNumeric[1]);if(!altNumeric[3]&&altDate&&altDate<today)altDate=valid(y+1,+altNumeric[2],+altNumeric[1]);}
    if(!altDate||altDate<today||altDate>max)continue;
    let altPeriod=null;if(/\\b(?:de|pela|na) manha\\b|\\bcedo\\b/.test(segment))altPeriod='morning';else if(/\\b(?:a|de|pela|na) tarde\\b/.test(segment))altPeriod='afternoon';else if(/\\b(?:a|de|pela|na) noite\\b/.test(segment))altPeriod='evening';
    let altTime=null,altRelation=null;const altClock=segment.match(/\\b(\\d{1,2})(?::(\\d{2})|h(?:\\s?(\\d{2}))?)\\b/);
    if(altClock){let h=+altClock[1],m=+(altClock[2]??altClock[3]??0);if(h>=0&&h<=23&&m>=0&&m<=59){altTime=String(h).padStart(2,'0')+':'+String(m).padStart(2,'0');altRelation=/\\b(?:apos|depois)\\b/.test(segment)?'after':/\\b(?:ate|antes)\\b/.test(segment)?'before':'exact';}}
    temporal_alternatives.push({date:iso(altDate),date_expression:altExpression,period:altPeriod,time:altTime,time_relation:altRelation});
  }
}
`;
parser.parameters.jsCode = parser.parameters.jsCode
  .replace(marker, alternativesCode + marker)
  .replaceAll("['home','service','professional','slot','resume']", "['home','service','professional','date_alternative','slot','resume']")
  .replace('time_relation,option_index}', 'time_relation,option_index,temporal_alternatives}');

const operational = node('Operational Guided Turn');
operational.parameters.jsonBody = '={{ JSON.stringify({ conversation_id: $("Prepare Contract").item.json.conversation_id, message_id: $("Prepare Contract").item.json.message_id, event_id: $("Prepare Contract").item.json.event_id, organization_id: $("Prepare Contract").item.json.organization_id, execution_id: $("Prepare Contract").item.json.execution_id, interpretation: $("Prepare Contract").item.json.interpretation }) }}';
node('README - Shadow').parameters.content = `## Candidate 1.9.6 — CONVERSATIONAL V2
Novo webhook isolado e inativo. Preserva todos os gates da ponte 1.9.5.
A interpretação estruturada agora transporta até três alternativas temporais e é enviada ao backend operacional.
O backend persiste a oferta apresentada, pergunta qual alternativa o cliente prefere e retoma pela escolha vigente.
enable_operational_bridge permanece false por padrão. Nenhuma fixture sintética alcança o caminho operacional.`;

const credentialsAfter = Object.fromEntries(workflow.nodes.filter((item) => item.credentials).map((item) => [item.name, item.credentials]));
if (JSON.stringify(credentialsBefore) !== JSON.stringify(credentialsAfter)) throw new Error('Credential references changed');
fs.mkdirSync(path.dirname(outputPath), { recursive: true });
fs.writeFileSync(outputPath, `${JSON.stringify(workflow, null, 2)}\n`, 'utf8');
console.log(JSON.stringify({ outputPath, active: workflow.active, nodes: workflow.nodes.length }));
