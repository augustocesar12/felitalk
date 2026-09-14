# FeliTalk — Roadmap de implementação

> Fase 1.5: schema aditivo genérico, lifecycle canônico, application services, assignment/SLA, entitlements, CRUD de oportunidades, rule engine, timeline e isolamento tenant entregues. Cutovers restantes são progressivos para preservar compatibilidade.

## Regras de execução

- Uma fase não autoriza big bang; entregar fatias verticais reversíveis.
- Não alterar migrations antigas; adicionar schema, backfill, dual read/write, cutover e remoção posterior.
- Cada fase atualiza este roadmap, o mapa de modernização e a dívida técnica.
- Métricas: módulos legados restantes, consumers migrados, dependências diretas de provider, arquivos >500 linhas, falhas de tenant tests, queries completas, cobertura crítica e eventos com retry/DLQ.

## Fase 0 — estabilização da auditoria

**Objetivo:** tornar baseline reproduzível e fechar lacunas de evidência.  
**Estado atual:** documentação criada; build aprovada; 43/373 testes falham; MySQL indisponível.  
**Legado envolvido:** configuração Vite distinta nas views de conversa; PHP default 8.2.  
**Manter:** Laravel 13, Vite, suíte existente.  
**Refatorar:** configuração de runtime/test e documentação de setup.  
**Substituir:** nenhuma função de negócio.  
**Novos componentes:** health checklist e baseline de métricas.  
**Migrations:** nenhuma.  
**Riscos:** mascarar falhas reais atrás do manifest; testar apenas SQLite.  
**Testes:** corrigir manifest e obter 373/373; rodar smoke MySQL.  
**Critérios de aceite:** build e suíte verdes; `migrate:status` acessível; inventário de volumes/índices; ambiente usa PHP 8.3.  
**Dependências:** banco local/CI e decisão sobre diretório Vite.

## Fase 1 — fundação tenant, mensageria e eventos

**Objetivo:** criar a fronteira moderna sem trocar toda a central.  
**Estado atual:** tenant manual; Meta/Evolution concretos; event bus parcial.  
**Legado envolvido:** webhook controllers, `IncomingMessageProcessor`, `OutboundMessageSender`, services WhatsApp.  
**Manter:** tabelas de mensagens/conversas inicialmente, idempotência, outbox, HMAC e permission service.  
**Refatorar:** event contracts, logging, jobs, policies e media flow.  
**Substituir:** condicionais de provider por `MessagingProvider`; direct calls por application facade.  
**Novos componentes:** TenantContext, DTOs inbound/outbound, provider registry, adapters Meta/Evolution, canonical type enum/value object, correlation IDs, DLQ/replay runbook.  
**Migrations:** adicionar `provider`, `provider_instance_id` e chave idempotente canônica se o schema aplicado exigir; índices tenant/consulta; tabela de audit domain se aprovada.  
**Riscos:** duplicar mensagens durante dual path; ordem de eventos; providers retornarem IDs diferentes.  
**Testes:** contract tests por adapter, webhook spoof/replay, duplicate delivery, tenant leak, crash pós-transporte, ordering.  
**Critérios de aceite:** webhooks passam por mesma facade; nenhum novo domínio referencia provider concreto; queue obrigatória fora de local/test; logs correlacionados.  
**Dependências:** Fase 0 e acesso sandbox Meta/Evolution.

## Fase 2 — atendimento moderno

**Objetivo:** separar lifecycle conversacional de ticket/venda e modernizar workspace.  
**Estado atual:** Conversation é agregado multifunção e controller tem 1.703 linhas.  
**Legado envolvido:** status, metadata, filtros, hierarquia, internal flow, telas Blade.  
**Manter:** dados, histórico, departamentos, mensagens, permissions e funcionalidades comprovadas.  
**Refatorar:** use cases de assign/transfer/status/SLA, queries e read models.  
**Substituir:** status implícitos, fila por query ad hoc e workspace monolítico.  
**Novos componentes:** ConversationApplicationService, status mapper/state machine, AssignmentPolicy, Queue/Team se necessário, ConversationContext/Topic, timeline projector e UI 3 colunas.  
**Migrations:** contexts/topics/assignments/SLA timers; colunas de status canônico somente via add/backfill.  
**Riscos:** perda de histórico, mudanças de permissão, divergência de unread/SLA.  
**Testes:** characterization do legado, state transitions, concurrent assignment, transfer, pagination, accessibility/responsive.  
**Critérios de aceite:** operações críticas fora do controller; estados documentados; desktop/tablet/mobile validados; dual read encerrado com reconciliação.  
**Dependências:** Fase 1.

## Fase 3 — videochamadas

**Objetivo:** integrar vídeo como processo da conversa.  
**Estado atual:** nenhum código LiveKit/TURN.  
**Legado envolvido:** nenhum; integra com conversa/mensagem/timeline.  
**Manter:** auth, tenant context, event bus e messaging.  
**Refatorar:** nenhuma área legada além dos pontos de extensão da UI.  
**Substituir:** nenhum módulo.  
**Novos componentes:** VideoRoom, VideoParticipant, VideoSession, VideoService, LiveKitAdapter, token endpoint e invite action.  
**Migrations:** três entidades com tenant, relacionamentos, lifecycle e índices.  
**Riscos:** token leakage, room collision, TURN/rede, consentimento e retenção.  
**Testes:** grants/expiry, cross-tenant denial, callbacks idempotentes, timeline e envio de convite.  
**Critérios de aceite:** secrets só no backend; convite nasce da conversa; início/fim auditados; falha não bloqueia chat.  
**Dependências:** Fases 1-2 e infraestrutura LiveKit/TURN.

## Fase 4 — automação e rules

**Objetivo:** substituir fluxos hardcoded por regras seguras e eventos versionados.  
**Estado atual:** chain de services e keyword routing; webhooks robustos parciais.  
**Legado envolvido:** auto reply, department selection, sales/payment prompts.  
**Manter:** outbox, deliveries, endpoint policy, HMAC e operações de retry.  
**Refatorar:** catálogo de eventos e entrega externa.  
**Substituir:** regras determinísticas em `if` por rules/actions gradualmente.  
**Novos componentes:** AutomationRule, ConditionEvaluator, ActionRegistry, RuleExecution, dry-run/simulator.  
**Migrations:** rules, conditions/actions JSON validados, executions e índices por tenant/trigger/priority.  
**Riscos:** loops, duplicidade, SSRF, regra custosa e ordem não determinística.  
**Testes:** operator allowlist, stop_processing, idempotência, loop guard, tenant, retry/backoff e contracts n8n.  
**Critérios de aceite:** nenhum código arbitrário; regras auditáveis/versionadas; n8n recebe apenas eventos; rollback por feature flag.  
**Dependências:** Fase 1 e eventos estabilizados.

## Fase 5 — AI Gateway e copiloto

**Objetivo:** unificar uso de IA com controle humano, custo e privacidade.  
**Estado atual:** OpenAI direto em quatro services; dados de IA na conversa.  
**Legado envolvido:** resumo, sales analysis, OCR e transcrição.  
**Manter:** features que entregam valor e `api_usage_logs`, após revisão.  
**Refatorar:** prompts, telemetria, filas, redaction e feature policy.  
**Substituir:** chamadas HTTP diretas por AIService/AIProvider.  
**Novos componentes:** AI Gateway, provider registry, feature handlers, budget/cache/policy, CopilotSuggestion.  
**Migrations:** usage/cost/latency/status normalizados e sugestões com lifecycle usar/editar/descartar.  
**Riscos:** vazamento de dados, custo, alucinação, prompt injection e lock-in.  
**Testes:** fake provider, tenant isolation, redaction, budgets, timeout/fallback e human confirmation.  
**Critérios de aceite:** IA não envia por padrão; custo e modelo rastreáveis; provider substituível; contexto mínimo.  
**Dependências:** Fases 1-2 e política de dados.

## Fase 6 — oportunidades

**Objetivo:** transformar conversa em processo comercial configurável.  
**Estado atual:** `crm_opportunities` experimental com stages de matrícula fixos.  
**Legado envolvido:** CRM view/controller e sales context.  
**Manter:** oportunidades/dados existentes por adapter e backfill.  
**Refatorar:** criação a partir da conversa e permissões.  
**Substituir:** `stage` string e kanban fixo.  
**Novos componentes:** Pipeline, PipelineStage, Opportunity, Activity e timeline integration.  
**Migrations:** pipelines/stages, novos campos de opportunity, foreign keys e backfill do CRM atual.  
**Riscos:** mapeamento de stages, moeda, ownership e relatórios.  
**Testes:** pipeline por tenant, transições, conversation→opportunity, forecast e authorization.  
**Critérios de aceite:** pipelines configuráveis; prefill correto; sugestões de IA exigem confirmação; eventos publicados.  
**Dependências:** Fases 1-2; Fase 5 opcional para sugestões.

## Fase 7 — pagamentos

**Objetivo:** desacoplar pagamentos da conversa e dos providers.  
**Estado atual:** funcional, três providers, service monolítico e venda de mesas acoplada.  
**Legado envolvido:** ConversationPayment, Department payment settings, PaymentFlowService e webhooks.  
**Manter:** registros, autenticação webhook e integrações validadas.  
**Refatorar:** lifecycle, reconciliation, events e credentials.  
**Substituir:** branching por provider com PaymentGateway adapters; settings em Department por GatewayAccount.  
**Novos componentes:** Payment, PaymentTransaction, PaymentGatewayAccount, gateway registry e reconciliation jobs.  
**Migrations:** novas tabelas/colunas, backfill e vínculo opcional à opportunity/conversation.  
**Riscos:** dinheiro, duplicidade webhook, refund, arredondamento, PCI/sensitive data.  
**Testes:** contract sandbox, idempotência, state machine, signature, cross-tenant, paid→opportunity/rule.  
**Critérios de aceite:** provider-neutral domain; ledger de tentativas; reconciliação; eventos canônicos; nenhuma credencial em URL nova.  
**Dependências:** Fases 1, 4 e 6 para automações comerciais.

## Fase 8 — expansões e extração do legado vertical

**Objetivo:** adicionar groups, campaigns, scheduling, knowledge base e analytics, e retirar vertical escolar do core.  
**Estado atual:** partes escolares ainda são centrais.  
**Legado envolvido:** Student, Classroom, ticket, inventory e event-table sales.  
**Manter:** módulos com demanda comercial comprovada como add-ons/bounded contexts.  
**Refatorar:** integrações por eventos/APIs.  
**Substituir/remover:** relações diretas do core após migração.  
**Novos componentes:** campaign/group capability matrix, scheduling, KB ingestion/search e analytics read models.  
**Migrations:** específicas, sempre tenant-aware; archives/exports antes de drop futuro.  
**Riscos:** escopo, custo de dados, provider capability e regressão de clientes legados.  
**Testes:** contract/capability, migration reconciliation, performance e privacy.  
**Critérios de aceite:** core não contém nomenclatura escolar; add-ons desacoplados; dados preservados; remoções aprovadas.  
**Dependências:** roadmap anterior e decisão de produto.

## Primeira fatia recomendada

1. corrigir baseline PHP/Vite/testes;
2. adicionar TenantContext e testes anti-IDOR sem trocar schema;
3. criar DTO inbound/outbound e `MessagingProvider` com adapters sobre os services atuais;
4. migrar apenas o envio de texto e um webhook inbound;
5. medir duplicidade, latência, falhas e paridade;
6. expandir para mídia/status; só então remover chamadas diretas.
