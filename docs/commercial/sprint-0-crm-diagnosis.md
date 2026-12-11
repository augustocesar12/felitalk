# Sprint 0 — F00: diagnóstico estático CRM e roteiro de homologação

Issue #112; data 11/12/2026. Veredito: causa de produção não confirmada; NO-GO para correção especulativa ou encerramento. Leitura da main via GitHub, sem execução ou dados reais.

## Evidências de código
| Evidência | Consequência possível, não diagnóstico de produção |
|---|---|
| routes/web.php e controllers CrmOpportunityController/OpportunityController | Duas rotas, dois models e duas features; usuário pode estar acessando o funil errado. |
| config/features.php e EntitlementService | opportunities mapeia legacy_key crm. Com licença, entitlement legado deve permitir e flag local não pode negar. Possível 403 se licença, perfil ou flag negar. |
| resources/views/opportunities/index.blade.php | Estado vazio quando não há pipeline ativo; é diferente de erro de acesso. Verificar configuração/etapas. |
| IntegrationCommandController | opportunity.create escreve CrmOpportunity; tela moderna lê Opportunity. Possível criação bem-sucedida invisível no funil moderno. |
| OpportunityService | Criação por conversa depende de TenantContext, stage válido e auditoria/evento. Mudança de etapa tem verificação de concorrência. |
| CrmOpportunity::stageOptions e config/product.php | Vocabulário legado de matrículas, não adequado como funil genérico sem decisão de migração. |

## Matriz de reprodução
Em homologação com dados sintéticos: registrar SHA da release e versão, organização de teste, papel, plano, licenciamento efetivo, feature flags, URL e resposta HTTP, log/correlation_id sanitizado. 
1. /crm e /opportunities: distinguir 403, 404, 500, vazio, erro JS ou persistência. Conferir menu correspondente e route:list. Testar usuário normal e viewer.
2. Para 403, seguir user.hasFeature -> Organization.hasFeature -> FeatureManager/EntitlementService ou PlanFeatureService; revisar licença real e cache, sem forçar feature.
3. Para vazio, verificar existência de pipelines ativos e etapas da organização e qual tabela possui oportunidades. Não criar pipelines/alterar dados sem autorização.
4. Para 500, capturar stack trace sanitizado e checar migrations, dependências e assets da release; para drag/drop conferir Network, status e CSRF.
5. Testar oportunidade manual, a partir de conversa, mudança de etapa, edição e detalhe conforme capacidade de cada módulo. Testar comando externo apenas em laboratório e comprovar em qual funil aparece.
6. Testar dois tenants, viewer sem escrita, feature negada, estágio de outro tenant/pipeline, retry idempotente, dados legados; nenhuma mensagem real enviada.

## Inspeção não destrutiva em ambiente autorizado
Registrar versão/SHA da release atual usando metadados de deploy (não assumir checkout git). Executar artisan route:list --path=crm, artisan route:list --path=opportunities e artisan migrate:status usando o wrapper PHP homologado. Conferir logs da requisição que falhou; não publicar dados pessoais/credenciais. Em consulta somente leitura e com schema confirmado, contar crm_opportunities, opportunities e pipelines ativos por organização; não usar consultas de escrita, não desabilitar entitlement.

## Plano de correção condicionado à evidência
403: corrigir configuração ou regressão na cadeia de licença/feature sem ampliar acesso. Pipeline vazio: configurar/provisionar pipeline via ação autorizada idempotente. Divergência de models: propor contrato versionado de criação moderna, compatibilidade de IDs/eventos e migração explícita; não mudar sem teste de consumidores. Erro de aplicação: PR mínimo com teste que reproduz falha. Caso ERPRO seja causa, registrar issue com evidência.

## Gate
Ainda faltam reprodução, causa raiz, teste de regressão executado, correção funcional, homologação visual e confirmação em produção pós-aprovação. #112 permanece aberta; não liberar F02–F05, automação CRM ou piloto. #104 e ERPRO #83 podem avançar em paralelo. Nenhuma alteração de código/entitlement ou dados neste PR.
