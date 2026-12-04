# FeliTalk — 1.9.8: entrada por áudio (fase 1)

## Diagnóstico

O job de transcrição concluía a gravação sem retomar o fluxo guiado. O normalizador 1.9.6 e ambos os controllers guiados exigiam texto. O novo evento não repete message.received, nem cria mensagem fictícia.

## Homologação (não ativar em produção automaticamente)

- Manter o workflow anterior intacto. Importar o candidato 1.9.8 inicialmente inativo; conferir HMAC e referências de credenciais. Os gates de operação permanecem desabilitados.
- Configurar um webhook explícito para message.transcribed na mesma organização e no mesmo receptor validado que message.received. Wildcard não recebe o novo evento, para evitar compartilhar transcrições com automações genéricas. Na troca do workflow, evitar dois receptores operacionais para o mesmo evento.
- Conferir licença de transcrição, configuração OpenAI e worker transcriptions; não há nova migration.
- Testar texto, áudio inicial, áudio de resposta, entrega repetida, áudio falho, troca para humano e outra organização. O corpo de áudio vem exclusivamente da transcrição persistida; o ID original é usado para idempotência.
- Áudio atrasado (mais de 30 minutos ou mensagem inbound posterior) não é aplicado; fica disponível no painel. Não há buffer de reordenação nesta fase. Reprocessamento manual forçado não gera novo turno.
- O evento só é publicado para o motor guiado tradicional autorizado e com assinatura explícita. Não cobre o motor services_v2.
- Para rollback, desativar a assinatura message.transcribed e retornar ao workflow anterior; texto permanece compatível.

## Próxima fase

A main já contém 1.9.6 (alternativas temporais) e 1.9.7 (ações versionadas); o endpoint operacional usa schema_version 1 e estado de um único serviço/profissional/horário em guided_scheduling. O ERPRO cria uma reserva por chamada com service_id, professional_id e starts_at; não assumir suporte atômico a grupos. Evoluir o contexto para solicitações por beneficiário com IDs estáveis, manter confirmação explícita e revalidar cada slot; avaliar modelo de beneficiário independente do contato e API de grupos antes de implementar. A notificação Android guided_booking não depende do tipo da mensagem; não alterar o app nesta fase.
