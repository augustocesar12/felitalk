# FeliTalk 1.9.9 — Fase 2A: coleta conversacional de grupo

Base: main após PR #78. Não é um motor de reserva em lote.

## Contrato e segurança

- Habilitação explícita por organização: settings.services_automation.group_intake_enabled = true (default false). Não altera engine, entitlement, aplicação, HMAC, handoff ou Message Governor.
- Novo estágio group_intake em guided_scheduling, com group.schema_version = 1, identificadores estáveis derivados da mensagem inicial, beneficiário (self/third_party/unspecified), serviços sugeridos e confirmados no catálogo, data individual, preferência mesmo dia e índice ativo.
- Sem nova migration. Nenhum POST ao ERPRO; no término, resumo de preferências e handoff preservando o rascunho.
- O contrato externo permanece V1; o candidato n8n 1.9.9 aceita o novo estágio e preserva áudio 1.9.8. Importar inativo e validar em homologação antes de habilitar flag; os gates anteriores permanecem false.
- Uma pessoa com dois serviços distintos ou grupos simples explicitamente identificados são tratados por regras determinísticas. O fluxo pede confirmação de serviços inferidos. Grupos complexos, alterações de beneficiários em fluxo já iniciado, nomes e preferências de profissionais, relação temporal e reconhecimento semântico amplo ainda não estão cobertos. Não se promete reserva de terceiros.
- Uma sessão expira conforme janela legada de 30 minutos. Cancelamento abandona somente o rascunho; não cancela reservas existentes.
- Rollback: desabilitar flag; rascunho ativo será encaminhado à equipe, sem reserva. Reverter workflow após escoar os rascunhos. Não ativar simultaneamente receptores operacionais duplicados.

## Validação

Testar mesmo dia, dias distintos, serviços diferentes, vários serviços por pessoa, quantidade sem beneficiário identificado, áudio, repetição, cancelamento, isolamento e handoff. Conferir ausência de criação de reservas durante a coleta.

## Fase 2B/3

Evoluir contrato semântico estruturado para múltiplas solicitações, identificação dos beneficiários, edição e remoção contextual, consulta de disponibilidade individual/combinada e confirmação. Auditar vinculação de terceiros no ERPRO antes de liberar gravação. Não assumir suporte atômico a grupo.
