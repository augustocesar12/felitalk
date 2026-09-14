# FeliTalk — Dívida técnica

> Fase 1.5: relações Student/Classroom saíram do Contact core e relações verticais de evento/inventário saíram de Conversation. UI escolar, prompts de pagamento, flags em Department e rotas legadas permanecem dívida isolada/congelada até telemetria e cutover posterior.

| ID | Descrição | Módulo | Risco | Impacto | Prioridade | Ação recomendada | Status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| FT-TD-001 | Views de conversa pedem `realtime-build`, mas Vite gera `build` | Front-end/testes | alto | 43 testes falham e tela pode retornar 500 | P0 | unificar build directory e adicionar smoke test | aberto |
| FT-TD-002 | PHP padrão do PATH é 8.2, projeto exige 8.3 | Runtime | médio | comandos falham no onboarding | P0 | fixar toolchain/documentar/verificar em script | aberto |
| FT-TD-003 | MySQL local indisponível durante auditoria | Banco | alto | schema/volume real não validados | P0 | restaurar serviço e executar diagnóstico | aberto |
| FT-TD-004 | Tenant isolation depende de filtros manuais | Multi-tenant | crítico | IDOR/vazamento entre empresas | P0 | TenantContext, scoped bindings/repositories e tests | aberto |
| FT-TD-005 | Cloud API pode aceitar assinatura ausente sem app secret | Webhook Meta | alto | spoofing em registro incompleto/legado | P0 | fail-closed fora de modo explícito de onboarding | aberto |
| FT-TD-006 | Provider Meta/Evolution selecionado por condicionais em vários services | Mensageria | alto | acoplamento e divergência | P0 | MessagingProvider + registry/adapters | aberto |
| FT-TD-007 | Não existem DTOs canônicos de mensagem | Mensageria | alto | payload de provider contamina domínio | P0 | Inbound/OutboundMessageDTO | aberto |
| FT-TD-008 | Dois caminhos conforme event engine on/off | Eventos | alto | comportamento não equivalente | P0 | facade única; transporte sync/async por adapter | aberto |
| FT-TD-009 | Evento falho bloqueia eventos posteriores da conversa | Eventos | alto | fila lógica paralisada | P0 | retry/DLQ/replay policy e alerta operacional | aberto |
| FT-TD-010 | `ProcessDomainEvent` define tentativas ilimitadas/sem teto (`tries=0`) | Filas | alto | poison event e consumo contínuo | P1 | política por erro, max attempts e DLQ | aberto |
| FT-TD-011 | `PaymentFlowService` tem 2.075 linhas | Pagamentos | alto | baixa testabilidade/manutenção | P1 | extrair use cases, lifecycle e gateway adapters | aberto |
| FT-TD-012 | `ConversationController` tem 1.703 linhas | Atendimento | alto | regras no controller e regressões | P1 | application services/queries/form requests | aberto |
| FT-TD-013 | Vários arquivos Blade têm 800–900 linhas e JS/CSS inline | UI | médio | evolução lenta e UX inconsistente | P1 | componentes, assets e design tokens | aberto |
| FT-TD-014 | `Conversation` representa atendimento, ticket, solicitação e venda | Domínio | alto | aggregate inchado | P1 | contexts e módulos separados via adapter | aberto |
| FT-TD-015 | Status misturam ticket e atendimento | Conversas | alto | transições inválidas e métricas ruins | P1 | state machine canônica + mapper legado | aberto |
| FT-TD-016 | Identidade do contato é telefone único | Contatos | alto | impede omnichannel e deduplicação | P1 | ContactIdentity e backfill/dual read | aberto |
| FT-TD-017 | CRM usa stages fixos escolares | Oportunidades | médio | não serve múltiplos segmentos | P1 | Pipeline/Stage configuráveis | aberto |
| FT-TD-018 | Gateways concretos escolhidos com `match` | Pagamentos | alto | lock-in e lógica duplicada | P1 | PaymentGateway contract/registry | aberto |
| FT-TD-019 | OpenAI chamado diretamente por feature services | IA | alto | lock-in, custo e policy dispersos | P1 | AI Gateway e AIProvider | aberto |
| FT-TD-020 | Dados operacionais excessivos em JSON metadata/settings/payload | Banco/domínio | médio | baixa integridade e busca difícil | P1 | promover campos estáveis para schema versionado | aberto |
| FT-TD-021 | CRM/listagens/relatórios usam `get()` e agregação em memória | Performance | alto | memória e latência com crescimento | P1 | paginação/cursor/read models/aggregate SQL | aberto |
| FT-TD-022 | Secrets permanecem em algumas URLs de webhook | Segurança | alto | vazamento em logs e proxies | P1 | header signature e rotação; compat temporária | aberto |
| FT-TD-023 | RBAC baseado em roles fixas | Autorização | médio | baixa granularidade e exceções | P1 | permissions catalog + policies | aberto |
| FT-TD-024 | Auditoria cobre plataforma, não todas as ações de domínio | Auditoria | alto | baixa rastreabilidade | P1 | audit trail actor/before/after/source | aberto |
| FT-TD-025 | Queue sync/cache file no ambiente auditado | Operação | alto | webhooks e IA podem bloquear requests | P1 | profiles de ambiente e readiness checks | aberto |
| FT-TD-026 | Scheduler registra somente expiração de carrinhos | Operação/privacidade | médio | retenção, recovery e manutenção dependem de cron manual | P1 | scheduler explícito e monitorado | aberto |
| FT-TD-027 | Logs não têm envelope de correlação uniforme | Observabilidade | médio | diagnóstico lento | P1 | structured log context e redaction | aberto |
| FT-TD-028 | Código/nomenclatura Portal Escolar/ETEC persiste | Produto/UI | médio | identidade e domínio incorretos | P2 | inventário e remoção progressiva | aberto |
| FT-TD-029 | Student/Classroom/Inventory/EventTable acoplados ao core | Arquitetura | médio | produto genérico limitado | P2 | extrair add-ons/bounded contexts | aberto |
| FT-TD-030 | LiveKit/video, rules, KB e copiloto inexistentes | Produto | médio | gaps do roadmap | P2 | implementar somente após fundações | aberto |

## Política de manutenção

- Atualizar status para `em análise`, `planejado`, `em andamento`, `validado` ou `removido`.
- Todo item P0/P1 precisa owner, critério verificável e link para teste/ADR antes da implementação.
- Não fechar dívida por mera movimentação de código; exigir redução mensurável de risco.
