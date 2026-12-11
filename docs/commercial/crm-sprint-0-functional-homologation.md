# Sprint 0 — F00: restauração funcional e homologação do CRM

Data: 11/12/2026. Referências: [FeliTalk #103](https://github.com/augustocesar12/felitalk/issues/103), [FeliTalk #112](https://github.com/augustocesar12/felitalk/issues/112), [PR #118](https://github.com/augustocesar12/felitalk/pull/118), [PR #117](https://github.com/augustocesar12/felitalk/pull/117), [ERPRO #83](https://github.com/augustocesar12/erpro/issues/83) e [ERPRO PR #98](https://github.com/augustocesar12/erpro/pull/98).

## Escopo e ambiente

Homologação executada em worktree isolada a partir de `origin/main` no SHA `54ea3a18502e75a6ea1e98391863c821e0b8a638`, com PHP 8.3.30, SQLite temporário e dados exclusivamente sintéticos. Nenhum dado, configuração, migration, merge ou deploy de produção foi alterado. O `MASTER_PLAN.md`, a baseline operacional, o histórico Git e os documentos do Sprint 0 foram revisados antes da correção.

## Diagnóstico e causa raiz

O FeliTalk mantém duas famílias de CRM por compatibilidade:

- `CrmOpportunity` / `crm_opportunities` / `/crm`: CRM escolar legado, com etapas fixas;
- `Opportunity` / `opportunities` / `/opportunities`: CRM genérico atual, com `Pipeline`, `PipelineStage`, atividades, auditoria, Kanban e criação a partir da conversa.

O comando versionado `POST /api/v1/integrations/commands`, no tipo `opportunity.create`, ainda persistia em `CrmOpportunity`. A interface principal, o menu, a listagem, o Kanban, a conversa e as automações atuais consultam `Opportunity`. O comando retornava HTTP 202, gravava um evento `opportunity.created` e parecia bem-sucedido, mas o registro não aparecia no CRM principal.

O mesmo caminho validava `crm`, enquanto a interface moderna valida `opportunities` (mapeado ao entitlement legado `crm`). Isso permitia divergência quando a configuração operacional negava especificamente `opportunities`: a interface ficava bloqueada, mas o comando ainda podia gravar no legado.

Não foi encontrada evidência de migration ausente ou schema incompatível na reprodução isolada. A ausência de pipeline ativo é um estado configurável já tratado pela interface; não deve criar dados silenciosamente nem justificar provisionamento automático no Sprint 0.

## Correção e compatibilidade

- O comando `opportunity.create` preserva rota, tipo, payload, `Idempotency-Key`, permissão `crm:write`, status HTTP e campos de resposta.
- Novos comandos criam a entidade canônica `Opportunity`, vinculada à conversa, contato, departamento, canal e à primeira etapa ativa do pipeline padrão ativo (ou primeiro pipeline ativo por ordenação).
- Sem pipeline e etapa ativos, o comando falha com HTTP 422 e mensagem acionável, sem gravar comando, evento ou oportunidade em qualquer tabela.
- A criação reaproveita `OpportunityService`, `TenantContext`, atividade, auditoria e `DomainEventBus`; a origem técnica e o ID da aplicação ficam em metadata.
- O gate passa a validar `opportunities`, preservando a autoridade do ERPRO e permitindo negação operacional local, sem criar ou ampliar entitlement.
- O evento mantém `opportunity_id` e recebe o campo aditivo `opportunity_type=opportunities` para remover ambiguidade sem quebrar consumidores tolerantes a campos extras.
- Registros em `crm_opportunities`, rotas `/crm` e testes do legado permanecem intactos. Não há dual write, backfill ou migração destrutiva.

## Homologação funcional e visual

Fluxos comprovados com dados sintéticos:

1. login de administrador e presença do item **Oportunidades** no menu;
2. Kanban com pipeline **Vendas**, etapas **Novo** e **Proposta**, contato e responsável;
3. mudança de **Novo** para **Proposta** com persistência após nova navegação;
4. listagem exibindo oportunidade, contato, responsável, etapa e valor formatado;
5. comando de integração idempotente criando uma única oportunidade visível em `/opportunities`;
6. recusa sem pipeline ativo, sem escrita parcial;
7. recusa por ausência de `crm:write`, entitlement negado, viewer e recursos de outro tenant;
8. CRM legado ainda cria e move seus próprios registros sem alteração.

Evidência visual observada no navegador local: Kanban renderizado com uma oportunidade sintética, movimentação para **Proposta** refletida na coluna e listagem posterior exibindo **Proposta** e `R$ 1.250,00`. Não foram usados dados reais de clientes.

## Testes

- Regressão focada antes da alteração: 38 testes, 170 asserções, aprovados.
- Regressão CRM/event engine após a alteração: 40 testes, 194 asserções, aprovados.
- Suíte completa: 1.033 testes, 1.026 aprovados, 7 ignorados e 6.257 asserções, sem falhas. A execução direta do PHPUnit carregou `zip` e o `openssl.cnf` da distribuição local do PHP, requisitos dos testes de anexos fiscais.
- Casos novos: persistência canônica e visibilidade no Kanban, idempotência, ausência de pipeline, permissão `crm:write`, entitlement `opportunities` e isolamento entre organizações.
- Formatação: Laravel Pint nos arquivos alterados.
- Validação de diff: `git diff --check` sem erros.

## Alterações estruturais

- Migrations: nenhuma.
- Endpoints: nenhum endpoint novo, removido ou renomeado.
- Contrato de request/response: preservado.
- Dados existentes: nenhuma conversão, exclusão ou backfill.
- Sprint 1: nenhuma funcionalidade iniciada.

## Riscos residuais e operação

- Registros históricos criados no legado pela API continuam em `crm_opportunities` e não aparecem automaticamente no CRM moderno. Qualquer migração exige inventário por tenant, regra de pipeline/etapa, mapeamento de IDs e plano separado, idempotente e reversível.
- Integrações que, indevidamente, consultem diretamente a tabela legada após receber `opportunity_id` deixarão de encontrar novos registros. O contrato público não oferece esse acesso; ainda assim, revisar consumidores conhecidos antes do deploy.
- Tenants sem pipeline ativo receberão 422 até configuração administrativa. Isso substitui sucesso invisível por falha diagnosticável e preserva dados.
- A versão de produção, dados, cache e migrations não foram inspecionados nem alterados. Antes de deploy, confirmar SHA da release, `route:list`, `migrate:status`, entitlements efetivos e contagens somente leitura por tenant conforme PR #118.
- Rollback de código: reverter o commit funcional. Não há rollback de migration. Oportunidades criadas no modelo canônico durante eventual uso não devem ser apagadas nem convertidas automaticamente.

## Veredito

GO para revisão do PR e homologação em staging autorizado. NO-GO para merge, deploy, migração de legado ou liberação do Sprint 1 sem revisão, CI verde e aceite explícito da issue #112.
