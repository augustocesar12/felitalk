# Assistente — histórico e isolamento de grupos
       
## Rollout
       
1. Validar o PR e aplicar release normal (incluindo a migration aditiva). Não alterar instâncias existentes.
2. Confirmar PHP 8.3 CLI e FPM com extensão zip, limites de upload e POST até pelo menos 50 MB (Nginx também), scanner ClamAV disponível para o usuário www, armazenamento privado e worker da fila assistant. Para arquivos TXT a extensão zip não é necessária.
3. Em /assistant, Histórico e importação: escolher o grupo autorizado, confirmar origem e carregar exportação TXT (até 5 MB) ou ZIP (até 50 MB, um TXT, até 1500 entradas e 100 MB descomprimidos). São aceitos formatos pt-BR Android/iOS, datas dia/mês/ano, até 10.000 mensagens.
4. Consultar situação. Mídias suportadas: JPEG/PNG/WebP, PDF, OGG/Opus, MP3, M4A, até 5 MB por arquivo, com validação MIME, scanner e quota. Arquivos não associados, ausentes ou rejeitados são sinalizados; não são extraídos para o filesystem com seus nomes originais. Vídeos e outros formatos ainda não são suportados. A importação pode ser parcial por tempo de execução; reenvie o mesmo arquivo para continuar. Para ZIP ambíguo (vários TXT ou nomes repetidos), preparar um ZIP com um TXT e mídias únicas.
5. Selecionar mensagens para análise individual ou lotes de até 10; revisá-las em Registros e conferências. A IA é opcional, usa o orçamento existente e nunca confirma automaticamente pagamentos, envia mensagens ou executa comandos históricos. Identidade no arquivo é um nome não autenticado. Confira a referência e possíveis registros semanticamente duplicados antes de postar. A exportação não contém IDs de mensagens originais: deduplicação por grupo, data, autor, texto e ocorrência, com exclusão conservadora do período a partir do primeiro recebimento ao vivo (inclusive minuto inicial). Não garante deduplicação semântica de exportações editadas.
6. Validar também consumidores diretos de eventos AMQP/n8n. O bloqueio do FeliTalk não protege workflows externos que enviam diretamente pelo Evolution. Só então alterar EVENT_IGNORE_GROUP para "false" no serviço evolution-go e recriar exclusivamente esse serviço, mantendo EVENT_IGNORE_STATUS "true".
7. Testar em grupo de atendimento autorizado pelo proprietário do número (não usar número de cliente para testes sem autorização): nenhuma conversa, contato, mensagem, menu, agendamento ou evento de automação deve surgir. Grupo autorizado do assistente: leitura normalmente, resposta apenas quando mencionado; outros grupos: ignorados.
       
## Recuperação
       
Se houver falha ou atividade indevida, restaurar EVENT_IGNORE_GROUP="true" e recriar o serviço. Não apagar instâncias, registros ou volumes. Fila com job interrompido abruptamente: verificar situação da importação, worker e arquivos privados temporários; o handler de falha marca a importação e remove o upload, mas encerramento forçado do processo pode exigir limpeza operacional. Dados já importados permanecem para reenvio idempotente.
