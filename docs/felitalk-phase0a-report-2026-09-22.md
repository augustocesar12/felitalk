# FeliTalk — Fase 0A: Production Hardening (22/09/2026)

## Escopo e base

Lidos `AGENTS.md`, `docs/MASTER_PLAN.md`, a auditoria Meta/multiprovider de 22/09/2026 e os fluxos reais de webhook, licença, envio, retry, filas e readiness. Baseline antes das alterações: 167 testes focados, 688 assertions, 0 falhas, com PHP 8.3.30. Sem migrations, alteração de endpoint, nova interface de provider ou implementação de Coexistência/CRM/FeliMeet.

## Alterações, motivo e comportamento

| Área | Antes | Agora |
| --- | --- | --- |
| Meta POST (`WhatsAppCloudApiWebhookController`) | App Secret ausente aceitava qualquer POST; só primeiro item de cada lote era tratado. | Cabeçalho de assinatura é checado antes do parsing JSON; segredo ausente ou HMAC incorreto retorna 401. Todos os entries/changes/messages/statuses são percorridos; todos os canais do lote são autenticados antes de gravar domínio. GET de verificação preservado. Logs de configuração não contêm segredo/payload; erros não registram mensagem de exceção. |
| Entitlement (`MessagingAccessPolicy`, `OnboardingManager`) | A entrada podia criar Contact/Conversation/Message antes da verificação de atendimento; o provider nem sempre era checado no outbound. | Política compartilhada verifica organização ativa/autorizada/provisionada, `attendance` (mapeado a `conversations`), entitlement Meta/Evolution, instância ativa e isolamento tenant. Conexão/reativação via onboarding exige atendimento e provider. Webhook autenticado mas não autorizado recebe HTTP 200 `entitlement_denied` antes de qualquer dado de atendimento; isso evita tempestade de redelivery. Não existe receipt técnico persistente sem schema: fica como dívida. |
| Worker e envio | Licença podia mudar entre enqueue e execução; caminho síncrono/retry não tinha gates consistentes. | `ProcessDomainEvent` revalida entrada antes de auto reply/menu/pagamento/automação e conclui evento sem efeitos se revogado. Enqueue do painel, `OutboundMessageSender`, retry e serviços diretos de provider revalidam contexto tenant, organização, entitlement e canal antes do efeito externo. O middleware do painel embutido, expiração de carrinho e callbacks de pagamento passam a estabelecer/limpar TenantContext. |
| Retry | 408/429/5xx/timeout podiam agendar retransmissão apesar de resultado incerto. | Retry automático exige classificação explícita `retryable_safe`; timeout e HTTP 408/429/5xx são `outcome_unknown` e exigem reconciliação. 4xx permanentes não são retransmitidos. Worker marca `sending` e `delivery_uncertain` antes da chamada: crash após aceitação do provider não causa replay automático. Sucesso limpa esses marcadores. A política é intencionalmente conservadora: o transporte atual não fornece prova confiável de `definitely_not_sent` para a maioria das falhas. |
| Idempotência inbound | Precheck `exists()` podia perder corrida e retornar 500. | Constraint única continua autoridade. Violação específica é convertida em `duplicate=true` somente se a mensagem esperada realmente passou a existir; outras violações continuam erro. |
| Retry job | Payload tinha só message ID. | Inclui organization ID, busca escopada e `TenantContext::run`, com limpeza ao final e revalidação antes do envio. |
| Poison event | Evento `failed` bloqueia posteriores na mesma conversa para manter ordering. | Regra de ordenação preservada; `messaging:status` agora expõe a contagem de pendentes bloqueados. `messaging:resolve ID retry|skip` continua sendo a liberação operacional explícita. Auto-skip seria inseguro por possíveis efeitos parciais; resolução estrutural fica para 0B. |
| Filas/readiness | Documentação sugeria filas configuráveis que os jobs não usavam, incluindo `automation` singular. | Exemplo `.env` usa `automations`; baseline operacional lista filas e templates Supervisor realmente usados. Roteamento de jobs/Supervisor não foi alterado para evitar divergência em instalações existentes. `ReadinessProbe` foi revisado, sem mascarar falha. |

## Arquivos

Alterados: `app/Http/Controllers/{WhatsAppCloudApiWebhookController,EvolutionGoWebhookController,ConversationMessageController,MetaWhatsAppOnboardingController}.php`, `app/Http/Middleware/AuthenticateEmbeddedSession.php`, `app/Services/Messaging/OutboundMessageSender.php`, `app/Services/WhatsApp/{WhatsAppCloudApiService,EvolutionGoService,OutboundMessageRetryService,MessageService}.php`, `app/Services/Events/EventCartService.php`, `app/Services/Payments/PaymentFlowService.php`, `app/Services/Onboarding/OnboardingManager.php`, `app/Jobs/{ProcessDomainEvent,RetryWhatsappOutboundMessage}.php`, `routes/event-engine.php`, `config/operations.php`, `.env.example`, `docs/operations/production-baseline.md` e testes Feature correspondentes. `app/Services/Messaging/MessagingAccessPolicy.php` é novo. Nenhuma migration; nenhuma rota/end-point novo.

## Testes

Acrescentados cenários de assinatura correta/incorreta/ausente/segredo ausente em produção, canal desconhecido, lote Meta misto com duplicata intermediária, entitlement de atendimento/provider, webhook Evolution suspenso, licença revogada após enqueue, retry cross-tenant, classificação 408/429/500/504/timeout e colisão de unique constraint simulada deterministicamente. Teste legado que esperava retry automático em 504 foi substituído por asserções de reconciliação e ausência de job. O teste de chamada direta ao provider agora define o TenantContext exigido pelo contrato.

Execução final: `php artisan test` com PHP 8.3.30 — **544 testes, 2.844 assertions, 0 falhas**. `git diff --check` sem erros. O teste de crash após resposta é coberto pelo estado durável `sending`/`delivery_uncertain` e pela guarda de não replay; teste de falha de transporte do event engine mantém essa asserção. A simulação da colisão unique usa mock porque SQLite de teste não reproduz duas conexões concorrentes com fidelidade de produção.

## Riscos e fase 0B

- **P1 — receipt técnico:** falta registro persistente de webhook autenticado negado por licença antes do domínio. Exigiria schema aditivo com organization/instance, provider event ID, decisão, timestamp e retenção; nenhuma migration foi criada. Backfill não é possível para eventos já descartados. Rollback da futura migration deve preservar export/auditoria antes de remover dados.
- **P1 — poison event:** falha anterior bloqueia eventos posteriores da conversa indefinidamente até operador executar `messaging:resolve`. Não liberar automaticamente sem estratégia para efeitos parciais/ordering. Criar alerta por idade/volume de eventos bloqueados e playbook de replay/skip na 0B.
- **P1 — Meta lookup:** Phone Number ID só existe em JSON da instância e é buscado varrendo instâncias; índice/constraint tenant-aware pode exigir migration aditiva futura com backfill e auditoria de duplicidades antes de criar unique.
- **P1 — reconciliação outbound:** `sending` antigo e `delivery_uncertain` exigem consulta humana ao provider. Não há idempotency key confiável da Meta no fluxo atual. Implementar painel/playbook e métricas antes de escala.
- **P1 — filas:** variáveis `QUEUE_*` parcialmente decorativas. Consolidar nomes com deploy atômico de produtores e Supervisor; nesta fase não há mudança de roteamento. Verificar configuração real, não presumir `.env.example` em produção.
- **P2 — lote heterogêneo:** se um único item usa Phone Number ID desconhecido, o lote inteiro é rejeitado sem escritas para não autenticar parcialmente dados desconhecidos. Monitorar e definir política de quarantine/receipt na 0B.

Não há migration inevitável para o hardening fail-closed realizado; receipt técnico persistente e lookup indexado são melhorias que requerem autorização de schema futura. O hardening permite começar o desenho/implementação incremental da Fase 1, mas **não** autoriza produção Meta nova/Coexistência enquanto P1 operacional e validação staging não forem fechados.

## Gate de staging/produção

Usar PHP 8.3 uniforme em CLI/FPM/workers; confirmar conexão RabbitMQ e consumo das filas `events`, `automations`, `default`, `payments`, `transcriptions`; scheduler e heartbeats frescos; inspecionar `failed_jobs`, `domain_events` failed/blocked, mensagens `sending` antigas, `delivery_uncertain` e queue lag. Testar webhook HMAC, redelivery e revogação de licença com instâncias reais em ambiente controlado. `health:ready` deve falhar se DB, queue ou worker obrigatório falhar; o banco local recusou 127.0.0.1:3306 e `QUEUE_CONNECTION=sync` local não evidenciam falha de produção.
