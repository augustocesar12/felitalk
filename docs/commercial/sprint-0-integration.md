# Sprint 0 — F01: integração e identidade

Referência #104, epic #103; F00 #112. Data 11/12/2026. Status: auditoria estática parcial; sem execução local ou produção.

- routes/web.php: /crm exige feature:crm (CrmOpportunityController); /opportunities exige feature:opportunities (OpportunityController). CrmOpportunity tem estágios fixos de matrícula, Opportunity possui Pipeline/PipelineStage e atividades, OpportunityService usa TenantContext, transação, auditoria e DomainEventBus.
- app/Models/Organization.php: hasFeature escolhe FeatureManager para catálogo moderno e PlanFeatureService para legado. config/features.php: opportunities usa legacy_key crm. EntitlementService: com licença, legado contratado é obrigatório e flag local pode negar, nunca conceder; sem licença há fallback. config/product.php ainda chama crm de CRM de matrículas. Não alterar flags sem evidência.
- app/Http/Middleware/EnsureFeatureEnabled.php: 403 se user não tem feature. Validar menus, perfis e licença efetiva no F00.
- IntegrationCommandController: capabilities vem de config/product; opportunity.create grava CrmOpportunity, enquanto módulo moderno lê Opportunity. Mensagens por OutboundIntentService, comandos idempotentes por aplicação e hash, escopos read/messages:send/crm:write. IDs/eventos das duas famílias podem colidir semanticamente; não redirecionar comando existente sem versão e migração.
- routes/api.php: integração existente e APIs móveis de scheduling; não acoplar módulo comercial à API de agenda. A identidade/licenciamento atual merece revisão de escopo; não assumir que o mesmo token dá acesso comercial.

## Proposta
Adotar Opportunity como candidato a CRM genérico após F00 homologado e plano de migração explícito. Conservar CRM legado e dados; não fazer dual write ou migração destrutiva. Definir namespace de oportunidade, mapping organização ↔ tenant/estabelecimento, vínculo de contato com cliente, entitlements opcionais, autorização no servidor e degradação graciosa. UI comercial usa APIs ERPRO, não mantém preço/cobrança autoritativos. n8n não contorna governança outbound.

Contrato compartilhado em commercial-contract-v0.1.md, canônico ERPRO. F01 precisa de revisão conjunta E01 e confirmação de F00; nenhum endpoint, credencial ou entitlement foi criado. Testes de contrato, auditoria completa de menus/policies, validação dos planos e prova de isolamento ainda pendentes. #104 permanece aberta.
