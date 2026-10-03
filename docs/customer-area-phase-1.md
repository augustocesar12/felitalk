# Área do Cliente — Fase 1 UI

Esta fase cria uma página visual separada do Dashboard operacional. A rota autenticada é `/customer-area`, disponível para o administrador da organização pelo item **Área do Cliente** da sidebar.

## Implementado

- layout responsivo com cards de resumo;
- filtro visual de período;
- Entitlements e Limites com barras e estados visuais;
- gráfico demonstrativo de mensagens com SVG/CSS nativo, sem nova dependência;
- custos de IA separados dos custos Meta;
- classificação e custos Meta condicionados ao entitlement existente `whatsapp_meta` (incluindo o alias já suportado `whatsapp-meta`);
- Portal do Cliente no ERPRO representado por botão desabilitado, sem URL inventada;
- FeliMeet e atividades recentes representados visualmente;
- dados demonstrativos centralizados em `CustomerAreaController` e identificados na interface.

## Ainda não implementado

- métricas e quotas reais;
- consultas ou agregações de mensagens;
- Meta API, classificação e custos reais;
- metering e custos reais de IA;
- integração, redirect ou SSO com o ERPRO;
- compra, troca de plano ou addons;
- API ou provisionamento do FeliMeet.

Nenhum dado demonstrativo é persistido. Esta fase não cria migrations, tabelas, APIs ou novas regras de entitlement.

As métricas locais reais e as decisões adotadas na etapa seguinte estão documentadas em `docs/customer-area-phase-2a.md`.
