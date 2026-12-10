# Fechamento consolidado do sprint de dezembro 2026

## PRs candidatos (nenhum merge/deploy autorizado pelo agente)
ERPRO #70 (segurança + CI), #72 (grupo atômico + conciliação); FeliTalk #90 (semântica 1.10.0, edição de rascunho, confirmação cliente e worker), #92 (agenda assistida, liberar proposta e conciliar), #93 (alertas), este PR de integração; App #7 (1.9.7 ícone), #8 (gates de release assinada). #89 XML/TXT já publicado por processo externo; #86/#87 anti-loop shadow e #88 histórico publicados.
Ordem operacional ERPRO #70/#72, FeliTalk #90/#92, demais independentes. Workflow de CI deste PR compõe SHAs em runner descartável, sem push e sem deploy. Verifique HEADs atuais antes da aprovação; se algum mudar, repetir com o candidato atualizado.

## Gate pré-produção
CI de cada PR e integração verde, backup/snapshot e versão anterior conhecida, deploy com flags desativadas. Conferir release, health, workers, migrations, entitlements, vínculo da organização e assinatura do artefato. Não habilitar automaticamente.
Workflow n8n 1.10.0: exportar versão ativa, importar candidato INATIVO, manter gates de contrato/bridge off, validar HMAC, idempotência, context_version, stage group_intake, evento message.transcribed e identidade do áudio; testar fixtures sintéticas sem POST real. Somente piloto: habilitar shadow/contexto, conferir eventos, depois bridge existente com allowlist; desligar workflow anterior apenas em cutover autorizado, sem dois consumidores ativos para o mesmo evento.

Flags por organização: group_intake_enabled, group_beneficiary_names_enabled, group_semantic_v2_enabled, group_dynamic_edits_enabled, group_booking_enabled, group_customer_confirmation_enabled. Preservar as demais chaves de services_automation. Ativar progressivamente e conferir regressão individual. Não autorizar terceiros por nome/telefone inferidos; operador valida identidade e autorização. Verificar escolha de horários, proposta com código, confirmação exata, oferta expirada, áudio atual/atrasado, cancelamento, mensagem posterior e takeover humano. Testar conflitos, rollback, timeout, retry idempotente, consulta de conciliação sem POST, push genérico; não enviar lembretes de terceiros sem autorização própria. Proposta não é hold.

## Atendimento
#82: com share_current_conversation_history false/true, validar atendentes de setores distintos, visibilidade e anexos, paginação e app. #83: preferências por conta/navegador, cursor, som desbloqueado por gesto, notificações nativas genéricas, multiabas e segundo plano (aba suspensa/fechada não garantida). #84: validar XML/TXT permitidos e rejeições por provedor, sem usar certificados reais nem arquivos sigilosos em fixtures. #85: manter shadow, medir falsos positivos, só propor enforce após aceite. 
Android: merge #7/#8, executar build manual release na main com secrets já configurados e fingerprint aprovada, validar atualização em aparelho, push em foreground/background e logout; publicar release somente após aceite.

## Rollback
Desativar novas flags do piloto, impedir novas propostas, conciliar tentativas pendentes antes de reiniciar contexto ou voltar release. Restaurar workflow anterior e evitar consumidores duplicados. Usar mecanismo de rollback da release FeliTalk; ERPRO FTP exige restaurar release/backup previamente identificado. Não reverter dados de reservas reais indiscriminadamente. Registrar evidências e fechar issues apenas com aceite. Este documento não comprova execução operacional.
