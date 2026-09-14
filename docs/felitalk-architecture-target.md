# FeliTalk — Arquitetura alvo

## Princípios

1. Conversa, contato, mensagem e contexto são domínio; Meta, Evolution, LiveKit, n8n, OpenAI e gateways são adapters.
2. Toda operação empresarial recebe `TenantContext` explícito e verificável.
3. Estado é persistido antes de eventos externos; n8n nunca é system of record.
4. Determinístico vai para rules; orquestração externa para n8n; semântico para AI Gateway.
5. Mudança será incremental, com ports/facades e adapters sobre o legado.

## Visão conceitual

```text
Web / Mobile / API / Webhooks
              │
        Application Layer
   Commands · Queries · Use Cases · DTOs
              │
 ┌────────────┼──────────────────────────────┐
 │            Domain                        │
 │ Conversations · Contacts · Messaging     │
 │ Routing · SLA · Timeline · Opportunities │
 │ Payments · Automation · Video · AI policy│
 └────────────┼──────────────────────────────┘
              │ ports
 Infrastructure adapters
 Meta · Evolution · n8n · OpenAI · LiveKit
 PagBank · Asaas · AbacatePay · Storage
              │
 MySQL · Outbox/Event Bus · Queue · Cache
```

## Bounded modules pragmáticos

| Módulo | Responsabilidade | Não deve conhecer |
| --- | --- | --- |
| Identity & Tenancy | tenant context, users, agents, RBAC | detalhes de canal |
| Contacts | pessoa/empresa, identidades, tags, custom fields | Meta/Evolution |
| Conversations | lifecycle, assignment, status, SLA, topic/context | payload de provider |
| Messaging | mensagem canônica, mídia, receipts, idempotência | regra comercial específica |
| Automation | events, rules, actions, deliveries | estado externo como fonte primária |
| Opportunities | pipelines, stages, activities, forecast | implementação do gateway |
| Payments | payment, transaction, gateway account, webhook | UI de conversa |
| Video | room, participant, session, invite | secrets LiveKit no front-end |
| AI | gateway, features, usage/cost/policy | provider fixo |
| Integrations | credentials, commands, webhooks, adapters | regra central de domínio |

## Ports principais

```php
interface MessagingProvider
{
    public function parseInbound(ProviderWebhook $webhook): InboundMessageDTO;
    public function send(OutboundMessageDTO $message): ProviderMessageResult;
    public function download(MediaReference $media): MediaStream;
}

interface PaymentGateway
{
    public function createPayment(CreatePaymentDTO $payment): GatewayPaymentResult;
    public function parseWebhook(ProviderWebhook $webhook): PaymentNotificationDTO;
}

interface AIProvider
{
    public function complete(AIRequestDTO $request): AIResultDTO;
}
```

Os nomes concretos devem ficar em `Infrastructure/*` e nunca no domínio.

## Modelo canônico incremental

### Contacts

```text
Contact
 ├── ContactIdentity(type, normalized_value, provider, verified_at)
 ├── ContactPhone
 ├── ContactEmail
 ├── Tags
 └── CustomFieldValues
```

Manter `contacts.phone` como coluna de compatibilidade durante backfill/dual read.

### Conversations

```text
Conversation
 ├── ConversationContext (contexto ativo/versionado)
 ├── ConversationTopic (assunto e origem)
 ├── Messages
 ├── TimelineEntries (projeção)
 ├── Assignments
 └── SLA timers
```

Status alvo: `new`, `waiting_agent`, `in_service`, `waiting_customer`, `waiting_internal`, `resolved`, `closed`. Um mapper traduz estados legados até o cutover.

### Messaging

`InboundMessageDTO` e `OutboundMessageDTO` incluem tenant, provider, provider message id, channel, identity, conversation reference, type, content, media, reply-to, timestamp e metadata sanitizada. Tipos: text, image, audio, video, document, location, contact, interactive, reaction e unsupported.

Idempotência deve ser única por tenant + provider + provider instance + provider message id, evitando colisão entre instâncias.

### Opportunities

```text
Pipeline ──< PipelineStage ──< Opportunity ──< OpportunityActivity
                                  │
                                  ├── Contact
                                  └── Conversation (opcional)
```

Estágios configuráveis por tenant substituem `CrmOpportunity::stageOptions()`.

### Rules

```text
AutomationRule
  trigger
  conditions[]  // operadores allowlist
  actions[]     // catálogo de handlers
  priority
  enabled
  stop_processing
```

Sem `eval`, scripts ou SQL arbitrário. Cada action é um handler testável, idempotente e tenant-aware.

## Event bus alvo

```text
Use case → transaction → aggregate/state + outbox event
                               ↓
                         async dispatcher
               ┌───────────────┼─────────────────┐
             projections       rules           integrations
                                               → n8n/webhooks
```

Envelope externo:

```json
{
  "id": "uuid",
  "event": "message.received",
  "version": 1,
  "occurred_at": "ISO-8601",
  "tenant_id": "...",
  "correlation_id": "...",
  "data": {}
}
```

Contratos devem ser versionados, livres de payload bruto de provider e cobertos por contract tests.

## Segurança e tenancy alvo

- `TenantContext` obrigatório em commands/jobs/events;
- repositories/query objects exigem tenant ou usam escopo controlado com escape explícito para plataforma;
- route binding scoped e policies por recurso;
- RBAC granular (`conversation.reply`, `payment.refund`, etc.);
- secrets cifrados, rotacionáveis e nunca em URL;
- webhooks fail-closed com timestamp, HMAC/token, replay window e idempotência;
- storage prefixado e autorizado por tenant;
- logs estruturados com correlação e redaction;
- data inventory, retenção e consentimento para IA/mídia.

## Video alvo

`VideoRoom`, `VideoParticipant` e `VideoSession` pertencem ao domínio. `LiveKitAdapter` cria sala/token no backend com expiração, grants mínimos, tenant e participant identity. Convite enviado por Messaging e eventos projetados na timeline. TURN é infraestrutura separada e não aparece em payload público.

## Compatibilidade

```text
Nova ConversationApplicationService
       ├── NewConversationRepository
       └── LegacyConversationAdapter (temporário)
```

Todo adapter temporário deve indicar condição de remoção, métrica de consumidores migrados e owner. Não criar novas features diretamente em `InternalServiceFlowService`, `PaymentFlowService` ou no metadata legado.
