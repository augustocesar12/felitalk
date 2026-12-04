# Fase 3A — interpretação semântica V2 para grupos

PR empilhado sobre Fase 2B (FeliTalk #80); dependência operacional ERPRO #70.

- Envelope HTTP permanece schema_version=1. Extensão opcional interpretation.group_semantics.schema_version=2, 1–6 solicitações, 1–5 consultas de serviços por solicitação, beneficiário literal, profissional/data/período como pistas, same_day e time_relationship como preferências não confirmadas.
- IA somente propõe; n8n valida schema, confiança e presença literal. Backend verifica evidência contra texto/transcrição persistidos e valida versão de contexto para início operacional de grupo. Não aceita IDs de cliente ou serviço fornecidos pela IA. A resolução de serviço usa catálogo real e a confirmação continua por pessoa.
- Flag group_semantic_v2_enabled junto de group_intake_enabled. Caso proposta não suportada chegue ao backend, encaminhar para revisão humana. Preserva contrato V1 e candidatos anteriores.
- Importar 1.10.0 inativo; gates AI/backend/operacional false. Não ativar em produção até homologação com fixtures de texto e áudio, flags e credenciais. Não envia diretamente ao WhatsApp.
- Escopo inicial: criação de rascunho de grupo a partir de interpretação estruturada. Pistas de profissional, data e relação temporal ainda não são executadas. Não implementa edição livre de grupo, reserva, identificação automática ou consulta de disponibilidade combinada. A Fase 2B continua exigindo revisão humana.
- CI da branch empilhada depende de retarget para main após Fase 2B; não fazer merge/deploy. Rodar suíte PHP e testes JS isolados antes de liberar.
