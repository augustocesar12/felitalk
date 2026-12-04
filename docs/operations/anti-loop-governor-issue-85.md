# Issue #85 — Política anti-loop no Governor (incremento 2)

## Escopo e comportamento

- Opt-in: MESSAGE_ANTI_LOOP_MODE=off (padrão). A configuração global, organização e instância do Governor também limitam o modo; a política global anti_loop deve ser explícita.
- Shadow: observa padrão de três pares inbound/resposta conversacional em 60 segundos, antes da quarta resposta. Não inicia pausa, não bloqueia envio.
- Enforce: suprime a resposta candidata; utiliza um evento auditável da conversa como âncora da pausa por 900 segundos, sem prolongar a pausa a cada nova tentativa. Após expiração, reavalia a sequência. Mensagens humanas e transacionais não são alvo da política. Não reenvia automaticamente mensagens suprimidas.
- Apenas fontes bot, automation, ai, integration e finalidades conversation, greeting, routing são consideradas. Histórico de mensagens é limitado e isolado por organização, instância e conversa. Não lê corpo nem dados pessoais; desconsidera inbound duplicado por ID do provedor e não usa conteúdo externo como autoridade.
- Reserva atômica do Governor e revalidação pré-transporte são reutilizadas. Um envio já iniciado não pode ser revogado. Reservas sending contam de forma conservadora; histórico incompleto ou não classificável pode não detectar loops. Não constitui identificação inequívoca de robô remoto.
- A decisão fica registrada em governor_reason_code e payload.governor_anti_loop; status suprimido tem descrição específica na interface onde displayStatusLabel é usado. Logs de detecção/pausa e shadow existentes permitem auditoria e contagem.
- Sem migration. A pausa e a liberação são registradas em conversation_events, não dependem da retenção de uma mensagem individual. Na primeira pausa são geradas notificações internas de banco para usuários ativos autorizados pela policy de resposta. Não há alerta push específico nem botão de liberação na interface. O operador de plataforma pode liberar uma conversa pelo comando governor:anti-loop-release, informando organização, instância, conversa, ator e motivo; o comando não reenvia mensagens anteriores.

## Homologação

1. Executar os testes com provider fake: php artisan test --filter=AntiLoopSequenceDetectorTest e php artisan test --filter=MessageGovernorScopedActivationTest. Executar suíte completa, Pint e workflows existentes.
2. Em ambiente isolado, manter o teto anti-loop off e verificar ausência de mudança de comportamento. Configurar shadow no teto de ambiente e em política global/tenant/instância, sem elevar os demais modos. Usar governor:mode --help e o procedimento de autorização existente; não alterar modos de produção.
3. Validar observações em logs e payload sem supressão; medir falsos positivos, consultas e latência. O workflow existente executa MessageGovernorAtomicMySqlTest em MySQL/MariaDB descartáveis; o novo teste verifica duas decisões simultâneas, uma pausa e zero chamadas ao provedor fake. Validar ainda retry, troca de configuração, latência e cobertura de ambos os provedores.
4. Apenas após aprovação, em homologação, usar enforce e confirmar supressão, ausência de chamada ao provedor, pausa fixa, expiração e atendimento humano.
5. Rollback: teto off, atualizar cache de configuração e reiniciar workers pelo processo de release; não apagar registros. Nunca mesclar automaticamente: o push na main inicia pipeline de produção.
6. Antes de considerar #85 encerrada: homologar concorrência específica da política, entrega das notificações internas, métricas operacionais e liberação auditada. O padrão alternado é heurístico; não cobre todos os tipos de loop. NO-GO operacional até validação e aceite.

