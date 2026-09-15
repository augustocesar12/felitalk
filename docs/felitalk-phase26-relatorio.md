# FELITALK — FASE 2.6 — ONBOARDING + n8n + IA

Data: 15/09/2026  
Escopo executado: código, mocks, testes e documentação locais. Nenhum aaPanel, servidor, SSH, Evolution, Meta, n8n, OpenAI ou gateway externo foi acessado.

## WhatsApp onboarding diagnosis

### QR Code

A implementação descartava o conteúdo de `/instance/connect`, fazia uma leitura imediata separada de `/instance/qr` e convertia erros HTTP ou QR vazio em falso sucesso. A correção normaliza primeiro a resposta do connect e usa `/instance/qr` somente como fallback; falha HTTP, JSON inválido e desafio vazio agora são erros estruturados.

Após a primeira implantação, o log de produção fornecido pelo operador mostrou HTTP 400 em `request_qr_code`, com duração aproximada de 5,1 s. A documentação oficial confirma que o connect é assíncrono. Foi acrescentada espera inicial e uma segunda tentativa limitada para o estado em que o QR ainda está sendo preparado.

### Pairing Code

O código vazio também era aceito como sucesso. A correção exige um desafio válido, classifica erros do provider e normaliza o telefone por configuração de país. Os formatos local, internacional com `+` e internacional em dígitos têm testes explícitos.

O log de produção fornecido mostrou HTTP 500 `failed to initialize client for pairing`. O adapter agora repete o pairing uma única vez após espera progressiva quando o cliente ainda não foi inicializado. Outros 4xx não são repetidos.

Uma segunda tentativa real fornecida pelo operador esgotou o retry em ambos os modos. A release oficial 0.7.2 do Evolution Go corrige exatamente a inicialização/espera do websocket antes de `PairPhone`. Como compatibilidade adicional, o FeliTalk agora consulta o status para aquecer o cliente antes do pairing e separa socket `Connected` de sessão WhatsApp `LoggedIn`. Persistência após isso indica necessidade de atualizar ou diagnosticar o serviço Evolution Go; não há novo retry infinito no FeliTalk.

O navegador também registrou `409` seguido de `502`. O connect agora é idempotente: estado local `connected` é reconciliado com `LoggedIn`, configurações antigas sem segredo de webhook são recuperadas e um conflito “conexão já em andamento” retoma a leitura do desafio. O `502 provider_initialization_failed` permanece intencional quando o Evolution Go não consegue criar o cliente após todas as tentativas.

### Corrections

- `MessagingConnectionProvider`, `ConnectionChallengeDTO` e `ConnectionStatusDTO` removem conhecimento do Evolution da UI/controller;
- correlation ID browser → controller → adapter → HTTP → resposta/log;
- timeouts de browser e backend, lock por organização e bloqueio de múltiplos cliques;
- estados `not_created`, `creating`, `awaiting_pairing`, `connected`, `expired` e `error`;
- reutilização de instância local após falha de criação;
- polling respeita o modo escolhido e não busca QR no pairing;
- expiração e geração de novo desafio sem recarregar a tela;
- mensagens seguras com diagnóstico interno sem segredos.

Documento operacional: [felitalk-whatsapp-onboarding.md](felitalk-whatsapp-onboarding.md).

## Event catalog e contrato n8n

O catálogo v1 centraliza mensagens, conversas, contatos, oportunidades, SLA, automação e os eventos assistivos de IA. O envelope entregue é:

```json
{
  "id": "uuid",
  "event": "message.received",
  "version": 1,
  "occurred_at": "ISO-8601",
  "tenant_id": "123",
  "correlation_id": "...",
  "data": {}
}
```

Payload bruto do provider, `message_data` e credenciais são removidos. A unicidade `(domain_event_id, automation_webhook_id)` mantém a criação idempotente; o consumidor deve deduplicar pelo cabeçalho/evento `id`.

### HMAC e replay window

A assinatura v1 é `HMAC-SHA256(timestamp + "." + raw_body, secret)`. São enviados `X-FeliTalk-Event-Id`, `X-FeliTalk-Timestamp`, `X-FeliTalk-Signature` e `X-FeliTalk-Signature-Version`. O verificador compartilhado rejeita assinatura adulterada e timestamp fora da janela configurável, padrão 300 s.

### Retry, DLQ e replay

- 2xx: `delivered`;
- 408, 429, 5xx, timeout/rede: retry exponencial limitado;
- demais 4xx: `failed` imediato para intervenção;
- esgotamento: `failed`, equivalente operacional à DLQ;
- cada tentativa registra número, status, HTTP, duração, erro e próxima disponibilidade;
- replay manual registra usuário, data, motivo e evento original, mantendo o mesmo event ID para deduplicação.

## AI Gateway

A fundação contém `AIProvider`, `AIProviderRegistry`, `AIService`, `AIFeaturePolicy`, `PromptCatalog`, `AIPrivacyMinimizer` e adapter `OpenAIProvider`. Controllers não conhecem OpenAI e testes substituem o provider por fake.

### Features e controle humano

- `summarizeConversation()`: atualiza o resumo sob demanda;
- `classifyIntent()`: retorna intenção e confiança estruturadas;
- `detectTopic()`: registra sugestão de tópico com `source=ai` e confirmação humana requerida;
- `suggestReply()`: insere texto no editor para usar, editar ou descartar; nunca envia;
- `detectOpportunity()`: grava apenas uma sugestão; nunca cria/move oportunidade.

A UI inicial do copiloto fica no contexto da conversa. Falhas de IA retornam aviso e não bloqueiam mensagem, assignment, SLA ou atendimento. O polling AJAX não chama endpoint de IA.

### Usage, cost, budget e privacy

Cada operação registra tenant, conversa, usuário, feature, provider, modelo, tokens, custo USD estimado, latência, status, versão do prompt e response ID. Orçamentos diário, mensal e diário por feature são lidos de `organization.settings.ai_budget`; ao atingir o limite, somente a operação de IA é bloqueada.

Prompts estão centralizados e versionados. A entrada usa no máximo 12 mensagens relevantes, limita comprimento e remove e-mail/telefone. Nome do contato, documentos, dados financeiros, anexos e payloads de provider não são incluídos pelo gateway inicial.

## Tests

Testes específicos adicionados:

- onboarding: 18 cenários/variações de sucesso, validação, falha e estado;
- n8n: envelope, HMAC, replay window, 4xx permanente, 408/429/5xx, DLQ e idempotência;
- IA: cinco features, schema inválido, budget, isolamento de tenant, privacidade, usage/custo e ausência de ação autônoma.

Resultado final:

| Verificação | Resultado |
|---|---|
| PHP 8.3 / PHPUnit | 483 testes, 2.566 asserções, aprovado |
| JavaScript / `node --test` | 4 testes, aprovado |
| Vite / `npm run build` | aprovado |
| Laravel Pint | aprovado |
| `composer validate --no-check-publish` | aprovado |
| `git diff --check` | aprovado |

O projeto não define um script `npm test`; por isso, a suíte JavaScript existente foi executada diretamente com o test runner do Node.

## Risks e production readiness

### Outros registros do log recebido

- `WhatsApp Cloud API ... unknown phone number ID 1154338384430273`: fluxo separado do Evolution Go. O webhook foi recusado corretamente porque não existe instância Cloud API ativa com esse `cloud_api_phone_number_id`. É necessário revisar o número/assinatura da Meta quando houver autorização; não é seguro associá-lo automaticamente a um tenant.
- `optmize namespace`: erro operacional de digitação. O comando Laravel correto é `php artisan optimize` (ou `php artisan optimize:clear` para limpar caches). Não há ocorrência de `optmize` no repositório local, indicando comando digitado ou tarefa externa ao código.

- **IMPLEMENTED:** sim, no código local.
- **TESTED LOCALLY:** sim; todos os checks registrados acima foram aprovados.
- **EXTERNALLY VALIDATED:** não; depende de autorização explícita.
- **PRODUCTION FAILURE OBSERVED:** sim, por logs fornecidos pelo operador; o patch posterior ainda não foi retestado externamente.
- **PRODUCTION READY:** ainda não declarado. É necessário homologar contratos reais do Evolution Go, receptor n8n e provider de IA, validar observabilidade no ambiente e executar plano de rollback.

O risco externo principal é variação do contrato/versão real do Evolution Go. O adapter aceita os formatos já conhecidos pelo projeto, mas somente uma tentativa real autorizada confirma endpoint, campos e momento de disponibilidade do desafio.
