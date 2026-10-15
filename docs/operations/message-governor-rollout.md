# Message Governor — rollout controlado das Fases 1–3

> Nota G0.1 (14/10/2026): este é o roteiro histórico das Fases 1–3. As etapas de ativação efetiva com flags globais **não** autorizam um canário por tenant na produção compartilhada. O escopo por tenant/instância/política e demais salvaguardas da G0.2 ainda não existem. Manter políticas efetivas desligadas nessa produção. Ver `message-governor-g01-integration.md`.

> Atualização G0.2-A: o controle persistente por escopo foi implementado localmente; ver `message-governor-g02a.md`. As seções abaixo que descrevem apenas flags globais são históricas e **não** são instruções de ativação atual. G0.2-A não conclui a homologação nem autoriza go-live.

Este roteiro prepara observação e smoke das políticas existentes. Ele não inclui aggregation, coalescing ou qualquer item da Fase 4.

## 1. Inventário do worktree

### Exclusivos do Message Governor

- Configuração: `.env.example`, `config/message_governor.php`.
- Persistência: `app/Models/ConversationMessage.php` e migrations `2026_10_07_000001_add_message_governor_foundation_to_conversation_messages.php` e `2026_10_07_000002_add_outbound_idempotency_to_conversation_messages.php`.
- Pipeline: `app/Jobs/ProcessDomainEvent.php`, `app/Providers/AppServiceProvider.php`, `app/Services/Messaging/OutboundMessageSender.php` e as classes novas em `app/Services/Messaging/` relacionadas a intent, dispatch, Governor, policies, handoff, cooldown, retry e delivery uncertain.
- Produtores convergidos: `IntegrationCommandController`, `TicketController`, `ActionRegistry`, `EventCartService`, `EventSalesFlowService`, `MeetingManager`, `PaymentFlowService`, `SalesMenuService`, `AutoReplyService`, `ConversationService`, `DepartmentSelectionService`, `InternalServiceFlowService`, `MessageService` e `OutboundMessageRetryService`.
- Catálogo/eventos: `app/Services/Messaging/EventCatalog.php`.
- Testes: `MessageGovernorPhaseOneTest`, `MessageGovernorPhaseTwoATest`, `MessageGovernorPhaseThreeATest`, `MessageGovernorPhaseThreeBTest`, `MessageGovernorPhaseThreeCTest`, `MessageGovernorPhaseThreeDTest`, `Architecture/OutboundProviderBoundaryTest`, além dos ajustes de expectativa em `EventEngineTest`, `ConversationInterfaceTest` e `EvolutionGoWebhookTest`.
- Documentação: `docs/architecture/message-governor-phase-1.md`, `docs/architecture/message-governor-phase-2.md` e este roteiro.

### Mudanças preexistentes não relacionadas

- Follow/navegação/paginação: `ConversationFollowController`, `ConversationFollow`, migration `2026_10_06_000001_create_conversation_follows_table.php`, `ConversationSyncController`, `routes/web.php`, CSS, views de conversas e `ConversationFollowAndNavigationTest`.
- Validação de pagamento de departamento: `DepartmentSettingsController` e `DepartmentPaymentSettingsTest`.

### Arquivos compartilhados

- `ConversationController`: contém tanto handoff/convergência outbound quanto follow, filtros e paginação.
- `ConversationMessageController`: contém intent/idempotência/handoff e também renderização de follow.
- `Conversation`: a alteração local observada é a relação `follows`; os campos usados pelo Governor já existiam.

Não separar esses arquivos por reset ou checkout destrutivo. A revisão/commit futuro deve selecionar hunks conscientemente.

## 2. Flags e shadow mode

```env
MESSAGE_GOVERNOR_ENABLED=false
MESSAGE_GOVERNOR_SHADOW_ENABLED=false
MESSAGE_HUMAN_PRECEDENCE_ENABLED=false
MESSAGE_COOLDOWN_ENABLED=false
```

`MESSAGE_GOVERNOR_ENABLED` é o master switch das decisões efetivas. Shadow só é ativo quando o master está desligado. Nesse modo as policies são avaliadas, um SUPPRESS é registrado como `message_governor.shadow_decision`, mas a mensagem persiste como `allowed/shadow_would_suppress` e segue para o provider.

Campos do log shadow: organização, conversa, mensagem, source, purpose, policy, decisão potencial, reason e versão. Conteúdo não é registrado.

Limitação: o auto-reply mantém seu gate legado enquanto o master está desligado. Portanto, um segundo auto-reply pode nem criar intent e não aparecer como shadow de cooldown. Validar `auto_reply/cooldown_active` em staging ou tenant isolado somente na etapa efetiva de cooldown.

## 3. Ordem de rollout

1. Staging, flags efetivas desligadas e `MESSAGE_GOVERNOR_SHADOW_ENABLED=true`: validar dedup em shadow.
2. Ainda em shadow, ligar apenas `MESSAGE_HUMAN_PRECEDENCE_ENABLED=true`: executar a matriz de handoff sem suppression efetiva.
3. Desligar shadow, ligar `MESSAGE_GOVERNOR_ENABLED=true`, manter human/cooldown desligados: validar dedup efetiva.
4. Ligar somente human precedence e repetir handoff, human pending, transferência A→B, closed, reopen e exceções.
5. Somente depois ligar cooldown; testar apenas `auto_reply` e seu override já existente.
6. Não configurar janelas comerciais para outras cooldown keys nesta etapa.

As flags são globais. Não existe override tenant-scoped do Governor. Primeira ativação efetiva não deve ocorrer simultaneamente em produção para todos os tenants; usar staging ou uma implantação/ambiente isolado com números e instâncias de teste. A configuração por instância do auto-reply altera apenas sua janela, não isola dedup ou human precedence.

## 4. Matriz de smoke

Em cada cenário registrar organização, conversa, mensagem, provider, horário, flags, status final e external ID, sem copiar conteúdo sensível.

| Cenário | Flags/premissa | Esperado |
| --- | --- | --- |
| Humano normal | master ligado | `human/conversation`, ALLOW, uma chamada, status final coerente |
| Bot normal | sem handoff | ALLOW |
| Handoff real | human ligada, bot pending | bot `suppressed/human_precedence`; humano ALLOW |
| Human pending | transferência para departamento sem responsável | automação conversacional continua `human_precedence` |
| Humano A→B | transferência direta | permanece `human_active`; bot não reativa |
| Closed | bot pending | `suppressed/conversation_closed`; mensagem explícita de encerramento passa |
| Reopen com assignment | atribuição preservada | `human_active` |
| Reopen de domínio | atribuição removida | `automation_active` e `conversation.automation_resumed` quando houve takeover |
| Transacional | human active | Payment/EventSales ALLOW |
| Notification/template | handoff | ALLOW |
| Integration | handoff | ALLOW por decisão arquitetural |
| Mesma idempotency key | duas requisições | uma mensagem lógica e uma chamada |
| Mesmo domain event | replay controlado | uma chamada |
| Retry seguro | classificação `transient_retryable` | mesma mensagem/chave, novo attempt |
| Delivery uncertain | timeout/resultado desconhecido simulado | sem retry automático; requer reconciliação |
| Dedup | master ligado, subflags desligadas | primeira ALLOW; segunda `duplicate_within_window` |
| Human/human repetido | master ligado | ambas enviadas |
| Auto-reply cooldown | cooldown ligada após etapas anteriores | primeiro ALLOW; segundo `cooldown_active` |

Não simular falha em provider de produção. Usar fake/stub ou ambiente de staging dedicado.

## 5. Meta e Evolution

Executar separadamente; um provider verde não comprova o outro.

| Cenário | Evolution | Meta |
| --- | --- | --- |
| Human send | validar em instância de teste | validar em número de teste |
| Bot send | validar | validar |
| Idempotency | validar uma chamada externa | validar uma chamada externa |
| Handoff suppression | provider recebe zero chamadas | provider recebe zero chamadas |
| Cooldown | validar auto-reply | validar auto-reply |
| Status webhook | sent/delivered/read/failed | sent/delivered/read/failed |
| Reply | external reply target correto | context message ID correto |
| Media | uma chamada e attachment correto | uma chamada e media ID correto |

## 6. SQL diagnóstico read-only

Todas as consultas exigem `:organization_id`. Nunca remover o filtro tenant em operação.

### Últimas mensagens governadas

```sql
SELECT cm.id, cm.conversation_id, wi.provider, cm.status,
       cm.outbound_source, cm.outbound_purpose, cm.idempotency_key,
       cm.send_attempts, cm.governor_status, cm.governor_reason_code,
       cm.governor_policy_version, cm.governed_at, cm.external_message_id,
       cm.created_at, cm.updated_at
FROM conversation_messages cm
JOIN whatsapp_instances wi
  ON wi.id = cm.whatsapp_instance_id
 AND wi.organization_id = cm.organization_id
WHERE cm.organization_id = :organization_id
  AND cm.direction = 'outbound'
ORDER BY cm.id DESC
LIMIT 100;
```

### Suppression por motivo/source/purpose/provider

```sql
SELECT wi.provider, cm.outbound_source, cm.outbound_purpose,
       cm.governor_reason_code, COUNT(*) AS total
FROM conversation_messages cm
JOIN whatsapp_instances wi
  ON wi.id = cm.whatsapp_instance_id
 AND wi.organization_id = cm.organization_id
WHERE cm.organization_id = :organization_id
  AND cm.direction = 'outbound'
  AND cm.governor_status = 'suppressed'
  AND cm.governed_at >= :window_start
GROUP BY wi.provider, cm.outbound_source, cm.outbound_purpose,
         cm.governor_reason_code
ORDER BY total DESC;
```

### Handoff/closed, dedup e cooldown

```sql
SELECT id, conversation_id, outbound_source, outbound_purpose,
       governor_reason_code, governed_at
FROM conversation_messages
WHERE organization_id = :organization_id
  AND governor_status = 'suppressed'
  AND governor_reason_code IN ('human_precedence', 'conversation_closed')
ORDER BY id DESC
LIMIT 100;

SELECT id, conversation_id, idempotency_key,
       governor_policy_version, governed_at
FROM conversation_messages
WHERE organization_id = :organization_id
  AND governor_reason_code = 'duplicate_within_window'
ORDER BY id DESC
LIMIT 100;

SELECT id, conversation_id, outbound_source, outbound_purpose,
       governor_policy_version, governed_at
FROM conversation_messages
WHERE organization_id = :organization_id
  AND governor_reason_code = 'cooldown_active'
ORDER BY id DESC
LIMIT 100;
```

### Takeover e retorno à automação

```sql
SELECT id, conversation_id, type, status, created_at
FROM domain_events
WHERE organization_id = :organization_id
  AND type IN ('conversation.human_taken_over', 'conversation.automation_resumed')
ORDER BY id DESC
LIMIT 100;
```

### Retry e delivery uncertain

```sql
SELECT cm.id, cm.conversation_id, wi.provider, cm.status,
       cm.idempotency_key, cm.send_attempts, cm.last_send_attempt_at,
       JSON_UNQUOTE(JSON_EXTRACT(cm.payload, '$.failure_class')) AS failure_class,
       JSON_EXTRACT(cm.payload, '$.delivery_uncertain') AS delivery_uncertain,
       cm.external_message_id
FROM conversation_messages cm
JOIN whatsapp_instances wi
  ON wi.id = cm.whatsapp_instance_id
 AND wi.organization_id = cm.organization_id
WHERE cm.organization_id = :organization_id
  AND cm.direction = 'outbound'
  AND (
    cm.send_attempts > 1
    OR JSON_EXTRACT(cm.payload, '$.delivery_uncertain') = TRUE
  )
ORDER BY cm.id DESC
LIMIT 100;
```

### KPIs do rollout

```sql
SELECT wi.provider, cm.outbound_source, cm.outbound_purpose,
       COUNT(*) AS outbound_requested,
       SUM(cm.status IN ('sent', 'delivered', 'read')) AS outbound_sent,
       SUM(cm.governor_status = 'suppressed') AS suppressed,
       SUM(cm.governor_reason_code = 'duplicate_within_window') AS duplicate_prevented,
       SUM(cm.governor_reason_code = 'human_precedence') AS human_precedence_suppressed,
       SUM(cm.governor_reason_code = 'cooldown_active') AS cooldown_suppressed,
       SUM(JSON_EXTRACT(cm.payload, '$.delivery_uncertain') = TRUE) AS delivery_uncertain,
       SUM(cm.send_attempts > 1) AS retried_messages,
       ROUND(
         100 * SUM(cm.governor_status = 'suppressed') / NULLIF(COUNT(*), 0),
         4
       ) AS suppression_rate_percent
FROM conversation_messages cm
JOIN whatsapp_instances wi
  ON wi.id = cm.whatsapp_instance_id
 AND wi.organization_id = cm.organization_id
WHERE cm.organization_id = :organization_id
  AND cm.direction = 'outbound'
  AND cm.created_at >= :window_start
GROUP BY wi.provider, cm.outbound_source, cm.outbound_purpose
ORDER BY wi.provider, cm.outbound_source, cm.outbound_purpose;
```

Alerta imediato:

```sql
SELECT id, conversation_id, status, governor_reason_code, governed_at
FROM conversation_messages
WHERE organization_id = :organization_id
  AND outbound_source = 'human'
  AND governor_status = 'suppressed'
ORDER BY id DESC
LIMIT 100;
```

Qualquer linha é incidente até investigação.

## 7. Concorrência em MySQL

Preparar um banco MySQL descartável e um adapter apenas de teste que grave cada chamada numa tabela-probe compartilhada. Não usar SQLite nem provider real.

### Dois workers, mesma mensagem

1. Persistir uma única `conversation_message` pending e seu evento.
2. Sincronizar dois processos independentes com uma barreira.
3. Liberar ambos para `OutboundDispatchService::dispatch(message_id)` no mesmo instante.
4. Confirmar no banco: uma transição `pending -> sending`, `send_attempts=1` e uma linha na probe do provider.
5. Confirmar que o segundo worker registra claim rejeitado e não chama o adapter.

### Claim concorrente com takeover

1. Worker A adquire claim e pausa, por test double, imediatamente antes de `DispatchSafetyRevalidator`.
2. Processo B atribui a conversa e persiste `conversation.human_taken_over`.
3. Liberar A; a revalidação deve gravar `suppressed/human_precedence` e a probe deve permanecer vazia.
4. Repetir com transferência de departamento (`human_pending`) e conversa closed.

Limite conhecido: existe uma janela residual entre o fim da revalidação e a entrada no adapter. Handoff após a chamada externa não pode desfazer envio; o resultado deve ser conciliado, nunca reenviado cegamente.

## 8. Rollback operacional

Alterar configuração pelo mecanismo operacional seguro, regenerar cache/ativar release e reiniciar workers. Não editar a árvore ativa nem executar rollback de schema como primeira resposta.

1. `MESSAGE_COOLDOWN_ENABLED=false`.
2. `MESSAGE_HUMAN_PRECEDENCE_ENABLED=false`.
3. `MESSAGE_GOVERNOR_ENABLED=false`.
4. Manter idempotência, atomic claim, retry safety e delivery uncertain ativos.
5. Confirmar configuração efetiva, reinício de workers, `/health/ready`, filas e logs.

As migrations permanecem aplicadas. Colunas nullable e índices não interferem no pass-through. O deploy versionado já executa migrate, ativação e restart dos workers por meio do runtime controlado.

## 9. GO / NO-GO

### GO

- migrations validadas na versão MySQL alvo e impacto de ALTER medido na cópia de produção/staging;
- suite e `git diff --check` verdes;
- smokes Evolution e Meta verdes para todo provider usado no rollout;
- zero mensagem humana suprimida;
- transacionais preservadas;
- handoff, human pending, closed e reopen coerentes;
- uma chamada por intenção nos testes de concorrência/idempotência;
- delivery uncertain sem retransmissão;
- queries/logs suficientes e rollback ensaiado.

### NO-GO

- qualquer human suppressed;
- transactional suprimida por human precedence/dedup;
- takeover não detectado ou bot após handoff;
- incompatibilidade/lock de migration não dimensionado;
- duas chamadas externas para a mesma intenção;
- delivery uncertain entrando em retry automático;
- primeiro uso efetivo global sem staging/provider smoke ou sem janela de rollback.

## 10. Alertas manuais

- aumento abrupto de `failed`, `delivery_uncertain` ou `send_attempts`;
- `human_active` falso em conversa de bot ou `automation_active` durante takeover;
- suppression rate fora do observado no shadow;
- qualquer `shadow_would_suppress` envolvendo source human ou purpose transactional;
- backlog/failed em `events` bloqueando mensagens posteriores da conversa.
