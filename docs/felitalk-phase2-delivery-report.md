# FELITALK — FASE 2 — relatório de entrega

## Latência antes

Não existe uma série histórica confiável no repositório e nenhum ambiente externo foi acessado nesta execução. Portanto, não há números de produção a declarar. O baseline qualitativo confirmado pelo código era: fallback de 30 segundos na conversa, 60 segundos na fila e possibilidade de uma atualização perdida nunca ser reconciliada enquanto o socket continuasse marcado como conectado.

## Gargalo identificado

- A reconciliação era interrompida quando o WebSocket parecia saudável, embora isso não provasse que todos os eventos da aplicação tinham chegado.
- A atualização da fila procurava contêineres que não existem mais no workspace atual e, por isso, não alterava a interface.
- Cada tentativa pretendia recarregar HTML amplo em vez de atualizar a conversa modificada.
- O histórico inicial carregava todas as mensagens visíveis.
- Não havia timestamps ponta a ponta suficientes para separar atraso de webhook, persistência, fila, broadcast e renderização.

## Alterações realtime

- Criado change feed monotônico e isolado por organização em `conversation_changes`.
- Criado `ConversationChangeRecorder` para registrar mudança após commit, correlation ID e timestamps.
- `ConversationChanged` mantém canais privados de organização/conversa e usa a fila dedicada `realtime`.
- O navegador busca novamente o estado autorizado no backend ao receber evento, mantendo o banco como source of truth.
- Telemetria registra provider, webhook, persistência, evento, início do job, dispatch do broadcast, recebimento no cliente e renderização.

## Queue lag

- O lag evento → início do worker e evento → dispatch do broadcast passou a ser observável.
- `php artisan realtime:latency-report --hours=24` calcula amostra, p50, p95 e p99 dos segmentos disponíveis.
- Foram preparados heartbeats independentes para `events`, `realtime` e `automation`.
- A instrumentação completa de jobs que futuramente usem uma fila separada chamada `messages` continua condicionada à existência dessa fila no desenho operacional.

## Reverb

- Criado template Supervisor exclusivo com `autostart`, `autorestart`, parada, reinício e rotação de logs.
- Caminho de execução aponta para o release estável `.current-release`, reduzindo o risco de processo antigo sobreviver a uma publicação.
- Readiness de produção passa a exigir Reverb e worker realtime quando as flags de produção forem habilitadas.

## Reconnect

- Reconciliation imediata ocorre em evento do socket, reconexão, retorno online e retorno da aba à visibilidade.
- A interface comunica “Conexão instável. Tentando sincronizar.” sem expor Reverb, RabbitMQ ou códigos de WebSocket.
- Uma sincronização solicitada durante outra fica pendente e é executada em seguida, evitando perda por corrida no cliente.

## Reconciliation

- `GET /conversations/sync?cursor=<id>` retorna somente mudanças posteriores ao cursor.
- Resultado respeita organização, permissão, departamento, busca e filtro da fila.
- O cursor avança inclusive sobre registros não visíveis, sem revelar dados de outra organização ou conversa não autorizada.

## Fallback

- Polling incremental permanece ativo como garantia de consistência: 10 segundos com socket saudável e 3 segundos em estado degradado.
- Não há reload de página nem recarga repetida do histórico completo.

## Fila de conversas

- Somente os cards alterados são substituídos.
- Preview, horário, unread, assignment, departamento, prioridade, SLA e ordenação passam a refletir o estado mais recente retornado pelo servidor.
- Nova atividade reposiciona o card de forma incremental e aplica realce curto.
- A fila continua sendo read model; nenhuma entidade persistente `Queue` foi criada.

## Mobile workspace

- Lista e conversa usam navegação full-screen abaixo de 768 px.
- Contexto/CRM abre em drawer secundário, sem terceira coluna no chat móvel.
- Composer considera safe area, viewport/teclado móvel, fonte que evita zoom no iOS e controles de no mínimo 44 px.
- Desktop mantém o workspace de três painéis.

## Nova mensagem e animação

- Mensagem recebida ganha feedback visual curto.
- Se o operador estiver no fim do histórico, ocorre auto-scroll.
- Se estiver lendo mensagens antigas, a posição é preservada e aparece o controle “novas mensagens”.
- As animações respeitam `prefers-reduced-motion`.

## Unread

- Total autorizado é recalculado pelo backend e atualiza fila, navegação e título `(N) FeliTalk`.
- Notificações do navegador continuam permission-based e a solicitação de permissão não se repete.
- Abas coordenam IDs já notificados com `localStorage`, `BroadcastChannel` e Web Locks quando disponível, reduzindo alertas duplicados.

## FeliMeet API boundary

- Definidos `MeetingProvider`, `FeliMeetApiAdapter`, `CreateMeetingDTO`, `MeetingDTO`, `MeetingInviteDTO` e `MeetingWebhookDTO`.
- Configuração contém `base_url`, `client_id`, segredo somente no backend e timeouts; integração permanece desabilitada por padrão.
- Falhas de conexão, 401/403, 429, 5xx e payload inválido são traduzidas para uma exceção do provider.
- Contrato provisório de endpoints e webhooks está documentado. Nenhuma UI, chamada real, LiveKit, TURN ou tabela legada de vídeo foi utilizada.

## Testes

- Suíte completa: 442 testes aprovados, 2.362 asserções.
- Testes novos cobrem isolamento entre organizações, autorização, sync incremental, remoção/filtros, histórico por cursor, telemetria, relatório de latência, heartbeat e boundary FeliMeet.
- `npm run build`, `composer validate --no-check-publish`, Pint e `git diff --check` aprovados.

## Teste distribuído

Não executado, pois requer autenticação e alteração de ambiente externo. O checklist para quatro ou mais conexões, redes distintas, inbound/outbound, assignment, transferência, status, troca Wi-Fi/4G, VPN, suspensão, background, múltiplas abas, indisponibilidade temporária do Reverb e recuperação por reconciliation está documentado em `docs/felitalk-phase2-realtime-mobile.md`.

## Riscos restantes

- Migração, Supervisor, variáveis e serviços precisam ser aplicados no ambiente alvo antes da validação real.
- Métricas só serão representativas depois de tráfego real atravessar toda a cadeia.
- Troca de rede, teclado em aparelhos reais, concorrência de atendentes, unread entre sessões e proxy/TLS precisam do teste distribuído.
- O change feed precisa de política de retenção definida depois que a primeira janela de medição indicar volume e necessidade operacional.
- Som de nova mensagem permanece desativado; uma preferência de produto e o comportamento esperado por dispositivo ainda precisam ser definidos antes de habilitá-lo.

## Métricas depois

O coletor e o relatório estão implementados, mas valores locais não substituem medições de produção. Após implantação autorizada, executar o roteiro distribuído e capturar o relatório de 24 horas para comparar p50, p95 e p99 com o baseline qualitativo do sistema anterior.

## Próxima etapa

1. Autorizar explicitamente o ambiente alvo.
2. Aplicar migração, configuração, Supervisor e restart controlado dos serviços.
3. Confirmar readiness e heartbeats.
4. Executar o teste distribuído e coletar métricas.
5. Corrigir qualquer gargalo medido antes de avançar para funcionalidades de menor prioridade.

