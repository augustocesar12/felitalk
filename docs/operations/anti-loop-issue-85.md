# Issue #85 — Anti-loop, incremento 1 (diagnóstico isolado)

## Auditoria inicial

O DeterministicMessageGovernor já coordena HumanPrecedencePolicy, DuplicateSuppressionPolicy e ConversationCooldownPolicy. GovernorScopeResolver resolve modos global, organização e instância; DispatchSafetyRevalidator revalida precedência humana e identidade contextual antes do transporte. Não adicionar um caminho paralelo de envio.

## Entrega

AntiLoopSequenceDetector é uma heurística pura: sinaliza o candidato a quarta resposta automática após três pares alternados inbound/resposta automática em 60 segundos, com inbound pendente. Eventos não conversacionais e rajadas de inbound interrompem a sequência estrita. A janela inclui sua borda inferior. Não identifica com certeza robôs remotos; conversas legítimas podem ter o mesmo padrão.

Sem ligação ao Governor, sem consultas SQL, sem feature flag ativa, sem supressão, sem suspensão persistente, sem alteração de configuração ou comportamento de envio. Os testes do detector são sintéticos. O limiar experimental não constitui política operacional.

## Próximo incremento

1. Auditar persistência dos eventos e classificação de fontes/purposes, incluindo mensagens legadas, status e retries. Construir leitura limitada, ordenada e deduplicada por identificador, isolada por organização/instância/conversa; não contar a própria mensagem candidata.
2. Preservar mensagens humanas, notificações legítimas e transações verificadas; não classificar payload externo como autoridade. Validar associação causal e mensagens fora de ordem.
3. Integrar ao Governor exclusivamente em shadow mode inicialmente. Auditar motivos e métricas sem texto de mensagens nem dados pessoais; avaliar falsos positivos e desempenho.
4. Projetar reserva atômica/revalidação pré-dispatch e suspensão controlada com escopo, expiração, reativação e alertas. Testar concorrência em MySQL/MariaDB, retries e múltiplos provedores.
5. Somente após homologação e autorização explícita discutir enforce e parâmetros definitivos.

## Gate

Executar php artisan test --filter=AntiLoopSequenceDetectorTest, Pint e regressão completa. Não mesclar nem implantar sem revisão. Issue #85 permanece aberta.
