import fs from 'node:fs';
import path from 'node:path';

const [inputPath, outputPath] = process.argv.slice(2);

if (!inputPath || !outputPath) {
  throw new Error('Usage: node prepare-guided-scheduling-1.9.3.mjs <input.json> <output.json>');
}

const workflow = JSON.parse(fs.readFileSync(inputPath, 'utf8'));
const credentialsBefore = Object.fromEntries(
  workflow.nodes
    .filter((node) => node.credentials)
    .map((node) => [node.name, node.credentials]),
);

const node = (name) => {
  const found = workflow.nodes.find((candidate) => candidate.name === name);
  if (!found) throw new Error(`Missing required node: ${name}`);
  return found;
};

workflow.name = 'FeliTalk | Agendamentos | Candidate 1.9.3';
workflow.active = false;
delete workflow.id;
delete workflow.versionId;
if (workflow.meta) delete workflow.meta.instanceId;

node('Webhook').parameters.path = 'felitalk-guided-scheduling-1-9-3-candidate';
node('Webhook').parameters.responseMode = 'lastNode';

node('Code in JavaScript4').parameters.jsCode = `const received = String(
  $json.felitalk?.signature ?? ''
)
  .replace(/^sha256=/i, '')
  .trim()
  .toLowerCase();

const calculated = String(
  $json.calculatedSignature ?? ''
)
  .trim()
  .toLowerCase();

if (!received || !calculated || received.length !== calculated.length) {
  throw new Error('Invalid FeliTalk HMAC signature');
}

let difference = 0;
for (let index = 0; index < received.length; index += 1) {
  difference |= received.charCodeAt(index) ^ calculated.charCodeAt(index);
}

if (difference !== 0) {
  throw new Error('Invalid FeliTalk HMAC signature');
}

return [
  {
    json: {
      ...$json,
      felitalk: {
        ...$json.felitalk,
        hmacValid: true
      }
    },
    binary: $input.item.binary
  }
];`;

node('Normalize Message').parameters.jsCode = `const root = $json;
const payload = root.body ?? root;
const data = payload.data ?? {};
const text = typeof data.body === 'string' ? data.body.trim() : '';
const normalizedText = text.toLowerCase().normalize('NFD').replace(/[\\u0300-\\u036f]/g, '').replace(/\\s+/g, ' ').trim();
const organizationId = payload.tenant_id ?? payload.organization_id ?? null;
const hmacValid = root.felitalk?.hmacValid === true;
const eligible = hmacValid
  && Number.isInteger(Number(organizationId))
  && Number(organizationId) > 0
  && (payload.event ?? payload.type) === 'message.received'
  && data.direction === 'inbound'
  && data.message_type === 'text'
  && text.length > 0
  && data.status === 'received';

return {
  json: {
    schema_version: payload.version ?? payload.schema_version ?? null,
    event_id: payload.id ?? payload.event_id ?? null,
    event_type: payload.event ?? payload.type ?? null,
    occurred_at: payload.occurred_at ?? null,
    organization_id: organizationId,
    conversation_id: data.conversation_id ?? payload.conversation_id ?? null,
    message_id: data.id ?? null,
    message_type: data.message_type ?? null,
    direction: data.direction ?? null,
    status: data.status ?? null,
    contact_phone: data.contact_phone ?? null,
    text,
    normalized_text: normalizedText,
    hmac_valid: hmacValid,
    eligible,
    execution_id: $execution.id,
  }
};`;

node('Rule Classifier').parameters.jsCode = `const text = $json.normalized_text ?? '';
const containsAny = (words) => words.some((word) => text.includes(word));
const greetings = ['oi', 'ola', 'bom dia', 'boa tarde', 'boa noite', 'hey', 'e ai'];
const pureGreeting = /^(?:oi|ola|bom dia|boa tarde|boa noite|hey|e ai)(?:[!,. ]+(?:tudo bem|como vai|beleza)\\??)?[!,. ]*$/.test(text);
const humanWords = ['falar com um atendente', 'falar com atendente', 'quero falar com um atendente', 'preciso de um atendente', 'atendimento humano', 'falar com uma pessoa', 'falar com alguem', 'me passa para um atendente', 'me transfere para um atendente'];
const schedulingWords = ['agendar', 'agendamento', 'marcar horario', 'marcar um horario', 'tem horario', 'horario disponivel', 'reagendar', 'remarcar', 'cancelar agendamento', 'meus agendamentos', 'confirmar presenca', 'cortar o cabelo', 'corte de cabelo', 'fazer a barba'];
const continuationWords = ['hoje', 'amanha', 'depois de amanha', 'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo', 'de manha', 'a tarde', 'de tarde', 'a noite', 'pode sim', 'fechado', 'isso mesmo', 'pode agendar', 'confirmar', 'o primeiro', 'o segundo', 'o terceiro', 'prefiro outro', 'outra pessoa'];
const commercialWords = ['preco', 'precos', 'valor', 'valores', 'plano', 'planos', 'contratar', 'orcamento', 'proposta', 'comprar'];
const billingWords = ['boleto', 'pagamento', 'fatura', 'cobranca', 'pix', 'segunda via', 'vencimento'];
const supportWords = ['erro', 'problema', 'falha', 'nao funciona', 'nao consigo', 'suporte', 'acesso', 'senha'];
const generalWords = ['como funciona', 'quero saber mais', 'mais informacoes', 'pode me explicar', 'tenho uma duvida'];
const temporalReference = /(?:^|\\s)(?:dia\\s+)?\\d{1,2}(?:[\\/-]\\d{1,2}(?:[\\/-]\\d{2,4})?)?(?:\\s|$)/.test(text);

let intent = 'unknown';
let department = null;
let confidence = 0;
let requiresAi = true;
let action = 'classify';

if (containsAny(humanWords)) {
  intent = 'human'; confidence = 1; requiresAi = false; action = 'handoff';
} else if (containsAny(billingWords)) {
  intent = 'billing'; department = 'financeiro'; confidence = 1; requiresAi = false; action = 'automation';
} else if (containsAny(schedulingWords) || containsAny(continuationWords) || temporalReference || /^(?:opcao\\s*)?[1-9]$/.test(text) || /^(?:sim|nao|ok|pode|confirmo|cancelar)$/.test(text)) {
  intent = 'scheduling'; department = 'agendamentos'; confidence = 1; requiresAi = false; action = 'guided_scheduling';
} else if (containsAny(commercialWords)) {
  intent = 'commercial'; department = 'comercial'; confidence = 1; requiresAi = false; action = 'automation';
} else if (containsAny(supportWords)) {
  intent = 'support'; department = 'suporte'; confidence = 1; requiresAi = false; action = 'automation';
} else if (containsAny(generalWords)) {
  intent = 'general'; confidence = 1; requiresAi = false; action = 'automation';
} else if (pureGreeting || greetings.includes(text)) {
  intent = 'scheduling'; department = 'agendamentos'; confidence = 0.9; requiresAi = false; action = 'guided_scheduling';
}

return { json: { ...$json, classification_source: 'rule', classification: { intent, department, confidence, requires_ai: requiresAi, action } } };`;

const aiNode = node('AI Classifier');
aiNode.parameters.responses.values[0].content = `Classifique a intenção principal da mensagem do cliente.

Use EXATAMENTE uma destas categorias:
scheduling - agendar, consultar, confirmar, reagendar ou cancelar horário; informar serviço, profissional, data, período ou escolher uma opção de uma oferta de agenda
commercial - preço, planos, proposta ou contratação que não seja preço de serviço para agendamento
billing - cobrança, boleto, pagamento, fatura, Pix ou vencimento
support - erro, problema técnico, acesso ou senha
human - pedido explícito para falar com pessoa ou atendente
general - informação geral sem relação com agenda
unknown - intenção insuficiente ou ambígua

Não transforme a palavra "segundo" isolada em escolha sem referência inequívoca. Mensagens sobre serviço, profissional, data ou período podem ser continuação de agendamento.

Mensagem:
{{ $json.text }}`;
aiNode.parameters.options.textFormat.textOptions.schema = JSON.stringify({
  type: 'object',
  properties: {
    intent: { type: 'string', enum: ['scheduling', 'commercial', 'billing', 'support', 'human', 'general', 'unknown'] },
    confidence: { type: 'number', minimum: 0, maximum: 1 },
    needs_human: { type: 'boolean' },
  },
  required: ['intent', 'confidence', 'needs_human'],
  additionalProperties: false,
}, null, 2);

node('Code in JavaScript5').parameters.jsCode = `const original = $('Normalize Message').item.json;
const aiNode = $('AI Classifier').item.json;
const raw = aiNode.output?.[0]?.content?.[0]?.text ?? aiNode.output ?? {};
let result = raw;
if (typeof raw === 'string') {
  try { result = JSON.parse(raw); } catch { result = {}; }
}
const allowed = new Set(['scheduling', 'commercial', 'billing', 'support', 'human', 'general', 'unknown']);
const intent = allowed.has(result.intent) ? result.intent : 'unknown';
const confidence = typeof result.confidence === 'number' ? result.confidence : 0;
const confident = confidence >= 0.80;
const resolvedIntent = confident ? intent : 'unknown';
return { json: { ...original, classification_source: 'ai', classification: { intent: resolvedIntent, confidence, needs_human: result.needs_human === true, requires_ai: false, action: resolvedIntent === 'scheduling' ? 'guided_scheduling' : (resolvedIntent === 'human' ? 'handoff' : 'automation') } } };`;

const alreadyAi = node('Already AI Classified?');
alreadyAi.parameters.conditions.conditions = [alreadyAi.parameters.conditions.conditions[0]];
alreadyAi.parameters.conditions.conditions[0].leftValue = '={{ $json.classification_source }}';
alreadyAi.parameters.conditions.conditions[0].rightValue = 'ai';

const router = node('Intent Router');
const unknownRule = router.parameters.rules.values.find((rule) => rule.outputKey === 'Desconhecido');
unknownRule.conditions.conditions[0].rightValue = 'unknown';

const http = node('HTTP Request');
http.parameters.headerParameters.parameters = [
  ...http.parameters.headerParameters.parameters.filter((header) => header.name.toLowerCase() !== 'idempotency-key'),
  { name: 'Idempotency-Key', value: '={{ $json.event_id }}' },
];
http.parameters.bodyParameters.parameters = [
  { name: 'event_id', value: '={{ $json.event_id }}' },
  { name: 'organization_id', value: '={{ $json.organization_id }}' },
  { name: 'conversation_id', value: '={{ $json.conversation_id }}' },
  { name: 'message_id', value: '={{ $json.message_id }}' },
  { name: 'execution_id', value: '={{ $json.execution_id }}' },
];
http.parameters.options = {
  timeout: 30000,
  response: { response: { fullResponse: true, neverError: true, responseFormat: 'json' } },
};

const ignoredNode = {
  parameters: {
    mode: 'runOnceForEachItem',
    jsCode: `return { json: { accepted: true, processed: false, outcome: 'ignored', reason: $json.eligible === false ? 'ineligible_event' : 'unsupported_intent', event_id: $json.event_id ?? null, execution_id: $json.execution_id ?? $execution.id } };`,
  },
  type: 'n8n-nodes-base.code',
  typeVersion: 2,
  position: [1392, 560],
  id: '4adf1105-2010-4bf5-b3c1-cd3b62dc2d6b',
  name: 'Ignored Event Result',
};

const resultNode = {
  parameters: {
    mode: 'runOnceForEachItem',
    jsCode: `const response = $json;
const statusCode = Number(response.statusCode ?? 200);
const body = response.body && typeof response.body === 'object' ? response.body : response;
const reason = body.block_reason ?? body.reason ?? body.code ?? null;
const outcome = body.outcome ?? body.status ?? (body.processed === true ? 'processed' : 'unknown');
if (statusCode === 429 || statusCode >= 500) {
  throw new Error('Retryable guided scheduling failure: HTTP ' + statusCode);
}
return { json: { accepted: statusCode >= 200 && statusCode < 500, processed: body.processed === true || outcome === 'processed' || outcome === 'sent', outcome, reason, http_status: statusCode, event_id: body.event_id ?? $('Normalize Message').item.json.event_id, organization_id: $('Normalize Message').item.json.organization_id, conversation_id: $('Normalize Message').item.json.conversation_id, message_id: $('Normalize Message').item.json.message_id, execution_id: $('Normalize Message').item.json.execution_id, response: body } };`,
  },
  type: 'n8n-nodes-base.code',
  typeVersion: 2,
  position: [1648, 144],
  id: '6bb97fc9-ea9f-4fe3-86a7-1b012d7137f6',
  name: 'Normalize Guided Result',
};

workflow.nodes = workflow.nodes.filter((candidate) => !['Ignored Event Result', 'Normalize Guided Result'].includes(candidate.name));
workflow.nodes.push(ignoredNode, resultNode);
workflow.connections['HTTP Request'] = { main: [[{ node: 'Normalize Guided Result', type: 'main', index: 0 }]] };
workflow.connections.Switch.main[1] = [{ node: 'Ignored Event Result', type: 'main', index: 0 }];
workflow.connections['Elegible Message?'].main[1] = [{ node: 'Ignored Event Result', type: 'main', index: 0 }];
workflow.connections['Already AI Classified?'].main[0] = [{ node: 'Ignored Event Result', type: 'main', index: 0 }];

for (const index of [0, 2, 3, 4, 5]) {
  workflow.connections['Intent Router'].main[index] = [{ node: 'Ignored Event Result', type: 'main', index: 0 }];
}

const credentialsAfter = Object.fromEntries(
  workflow.nodes
    .filter((candidate) => candidate.credentials)
    .map((candidate) => [candidate.name, candidate.credentials]),
);
if (JSON.stringify(credentialsBefore) !== JSON.stringify(credentialsAfter)) {
  throw new Error('Credential references changed while preparing candidate');
}

fs.mkdirSync(path.dirname(outputPath), { recursive: true });
fs.writeFileSync(outputPath, `${JSON.stringify(workflow, null, 2)}\n`, 'utf8');
console.log(JSON.stringify({ outputPath, active: workflow.active, nodes: workflow.nodes.length, credentials: Object.keys(credentialsAfter) }));
