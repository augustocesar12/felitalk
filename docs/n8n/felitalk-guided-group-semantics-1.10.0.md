# Fase 3A — interpretação semântica V2 para grupos

Reconciliação do PR #81 sobre main após #88; dependência operacional ERPRO #70.

- Envelope HTTP permanece schema_version=1. Extensão opcional interpretation.group_semantics.schema_version=2, 1–6 solicitações, 1–5 consultas de serviços por solicitação, beneficiário literal, profissional/data/período como pistas, same_day e time_relationship como preferências não confirmadas.
- IA somente propõe; n8n valida schema, confiança e presença literal. Backend verifica evidência contra texto/transcrição persistidos e valida versão de contexto para início operacional de grupo. Não aceita IDs de cliente ou serviço fornecidos pela IA. A resolução de serviço usa catálogo real e a confirmação continua por pessoa.
- Flag group_semantic_v2_enabled junto de group_intake_enabled. Caso proposta não suportada chegue ao backend, encaminhar para revisão humana. Preserva contrato V1 e candidatos anteriores.
- Importar 1.10.0 inativo; gates AI/backend/operacional false. Não ativar em produção até homologação com fixtures de texto e áudio, flags e credenciais. Não envia diretamente ao WhatsApp.
- Escopo inicial: criação de rascunho de grupo a partir de interpretação estruturada. Pistas de profissional, data e relação temporal ainda não são executadas. Não implementa edição livre de grupo, reserva, identificação automática ou consulta de disponibilidade combinada. A Fase 2B continua exigindo revisão humana.
- CI do PR contra main; não fazer merge/deploy automaticamente. Rodar suíte PHP e testes JS isolados antes de liberar.

## 3B — alteração determinística durante coleta
Flag `services_automation.group_dynamic_edits_enabled=true`, off por padrão. Aceita alteração de data, substituição/adição de serviço ou remoção de beneficiário com alvo inequívoco. Não altera reservas nem rascunhos em handoff; outros campos são preservados. Não é interpretação livre completa; referências ambíguas pedem esclarecimento. Homologar antes de ativar.
