# FELITALK — FASE 2.6 — ONBOARDING + n8n + IA

Data: 15/09/2026  
Escopo inicial executado: código, mocks, testes e documentação locais. Em 15/09/2026, após autorização explícita do operador, foi realizada uma intervenção limitada no aaPanel, PostgreSQL e RabbitMQ do stack Evolution Go e uma homologação do QR no FeliTalk. Meta, n8n administrativo, OpenAI e outros gateways não foram acessados.

## WhatsApp onboarding diagnosis

### QR Code

A implementação descartava o conteúdo de `/instance/connect`, fazia uma leitura imediata separada de `/instance/qr` e convertia erros HTTP ou QR vazio em falso sucesso. A correção normaliza primeiro a resposta do connect e usa `/instance/qr` somente como fallback; falha HTTP, JSON inválido e desafio vazio agora são erros estruturados.

Após a primeira implantação, o log de produção fornecido pelo operador mostrou HTTP 400 em `request_qr_code`, com duração aproximada de 5,1 s. A documentação oficial confirma que o connect é assíncrono. Foi acrescentada espera inicial e uma segunda tentativa limitada para o estado em que o QR ainda está sendo preparado.

### Pairing Code

O código vazio também era aceito como sucesso. A correção exige um desafio válido, classifica erros do provider e normaliza o telefone por configuração de país. Os formatos local, internacional com `+` e internacional em dígitos têm testes explícitos.

O log de produção fornecido mostrou HTTP 500 `failed to initialize client for pairing`. O adapter agora repete o pairing uma única vez após espera progressiva quando o cliente ainda não foi inicializado. Outros 4xx não são repetidos.

Uma segunda tentativa real fornecida pelo operador esgotou o retry em ambos os modos. O log interno completo do Evolution Go confirmou posteriormente a causa raiz: `failed to upgrade database ... pq: sorry, too many clients already`. O cliente WhatsApp não chega a ser criado porque o PostgreSQL do provider recusa a conexão; o QR 400 e o pairing 500 são efeitos dessa falha. A release 0.7.2 ainda é recomendada, e o FeliTalk mantém a compatibilidade que aquece o cliente antes do pairing e separa socket `Connected` de sessão WhatsApp `LoggedIn`, mas atualização, AJAX ou mais retries não resolvem o banco saturado.

O navegador também registrou `409` seguido de `502`. O connect agora é idempotente: estado local `connected` é reconciliado com `LoggedIn`, configurações antigas sem segredo de webhook são recuperadas e um conflito “conexão já em andamento” retoma a leitura do desafio. O `502 provider_initialization_failed` permanece intencional quando o Evolution Go não consegue criar o cliente após todas as tentativas.

O reparo no ambiente externo foi autorizado e executado: 96 sessões ociosas da API foram encerradas, `idle_session_timeout=5min` foi aplicado a `evogo_auth` e `evogo_users`, somente `evolution_go_api` foi reiniciado e o total caiu de 105 para 9 conexões imediatamente após o saneamento. Depois do reinício e da homologação, havia 13 conexões totais. O QR passou a ser gerado e exibido, com `/instance/status` e `/instance/qr` respondendo HTTP 200. Detalhes: [relatorio-incidente-evolution-go-2026-09-15.md](operations/relatorio-incidente-evolution-go-2026-09-15.md).

O mesmo log revelou a ausência das filas RabbitMQ `automations`, `default` e `transcriptions` no vhost `felitalk`. Elas foram declaradas como duráveis; `events` e `realtime` foram preservadas, e o erro repetitivo deixou de aparecer na janela observada.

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
- **EXTERNALLY VALIDATED:** parcialmente; geração e exibição do QR, endpoints de status/QR, webhook e infraestrutura RabbitMQ foram validados em produção.
- **PRODUCTION FAILURE OBSERVED:** sim; causa identificada e mitigada no PostgreSQL, com homologação posterior aprovada.
- **PRODUCTION READY:** onboarding QR operacional, mas a fase completa ainda depende da leitura do QR até `LoggedIn=true`, homologação do receptor n8n e provider de IA, observabilidade continuada e plano de rollback.

O esgotamento foi mitigado e o contrato real de geração do QR foi homologado. O risco residual principal é o vazamento conhecido de conexões durante reconexões: o timeout limita o impacto, mas não substitui uma correção do ciclo de vida dos pools no Evolution Go. Também permanece pendente validar o login final no aparelho e o modo de código numérico.
