# FELITALK — FASE 2.5

## HOMOLOGAÇÃO E REFINAMENTO

Data: 15/09/2026. Escopo executado: código, fixtures locais, testes automatizados, build, instrumentos de medição e documentação operacional.

**Resultado: implementação local avançou; homologação comercial não concluída.** Nenhum acesso a aaPanel, GitHub autenticado, FeliTalk autenticado, servidor externo, SSH, Meta ou gateways foi realizado. Não houve deploy, purge operacional ou alteração de infraestrutura.

Este relatório complementa o relatório geral e substitui suas recomendações sobre produção síncrona: **o perfil produtivo desta fase preserva RabbitMQ e workers**. A retirada do WebSocket se restringe à atualização do atendimento.

## AJAX SYNC PERFORMANCE

O caminho vazio retorna exatamente `{"cursor":0,"changes":[]}` para o cursor utilizado no teste. Não carrega cards nem calcula `SUM(unread_count)`. O tamanho aumenta apenas com os dígitos do cursor.

O endpoint verifica watermark, primeiro ID retido e mudanças seguintes. A amostra local teve quatro consultas totais na maioria das chamadas, incluindo middleware; cinco na primeira chamada. O teste dedicado verifica que o caminho vazio não consulta a tabela de conversas.

Também foram implementados:

- snapshot autorizado da página, com até 20 cards;
- sincronização da lista lateral enquanto o chat está aberto;
- bloqueio compartilhado entre requisições de inbox e mensagens na mesma aba;
- timeout de 10 segundos e backoff progressivo limitado a 15 segundos;
- nenhuma nova requisição quando offline, aba oculta ou sessão incorporada encerrada;
- retomada imediata ao voltar à aba ou ficar online;
- continuação de mensagens em blocos de até 100;
- envio de versões de mensagens observadas para evitar retransmissão de HTML inalterado;
- estado de conexão apresentado sem detalhes de infraestrutura.

O intervalo normal continua em **2 segundos após a conclusão da chamada**. Não foi ajustado com base em suposições de capacidade.

## REQUEST RATE

Teste de carga real ainda não executado. Foi preparado `scripts/load/polling.k6.js`, com patamares de 10, 25, 50, 100 e 200 operadores e sessões sintéticas distintas.

| Operadores | Projeção máxima inbox-only a cada 2 s |
| ---: | ---: |
| 10 | 5 req/s |
| 25 | 12,5 req/s |
| 50 | 25 req/s |
| 100 | 50 req/s |
| 200 | 100 req/s |

Valores teóricos. Chat aberto também consulta últimas mensagens; duração das chamadas, notificações e outros componentes alteram o total. O teste k6 não substitui homologação do navegador.

## P50 / P95 / P99

Última medição da suíte completa: 50 chamadas **sequenciais**, PHP 8.3.30, PHPUnit, banco SQLite em memória, sem HTTP socket ou PHP-FPM.

| Medida | p50 | p95 | p99 |
| --- | ---: | ---: | ---: |
| Duração da chamada no harness | 2,417 ms | 3,768 ms | 4,611 ms |
| Tempo das consultas | 0,120 ms | 0,190 ms | 0,260 ms |
| Número de consultas | 4 | 4 | 5 |
| Resposta | 25 bytes | 25 bytes | 25 bytes |

Essa amostra confirma o comportamento do caminho vazio local. **Não comprova capacidade para 200 operadores, latência de MySQL ou desempenho produtivo.** Não existe série comparável do código anterior para declarar ganho percentual.

## DATABASE LOAD

CPU do banco, conexões simultâneas, PHP-FPM, CPU/RAM do servidor e planos reais MySQL: **pendentes de ambiente autorizado**.

O arquivo `scripts/load/mysql-sync-audit.sql` prepara EXPLAIN e leitura de índices, tamanho da tabela e contadores de conexões. Não foi executado em banco operacional.

O snapshot usa leitura paginada de candidatos, mas filtros como `outside_hours` ainda podem percorrer muitos registros. O polling de mensagens mantém consultas de autorização e de mensagens observadas; precisa de medição separada do feed vazio.

## CHANGE FEED

Índices encontrados na migration existente:

- `(organization_id, id)`;
- `(organization_id, conversation_id, id)`;
- `(correlation_id, created_at)`.

O primeiro corresponde ao predicado `organization_id = ? AND id > ? ORDER BY id LIMIT 101`. Isso é análise de schema; a escolha do índice pelo MySQL ainda não foi comprovada com EXPLAIN.

Nova tabela: `conversation_change_watermarks`. Ela preserva o maior cursor removido por organização, inclusive quando todos os registros antigos forem purgados.

## RETENTION

Nenhuma janela arbitrária foi definida. Sem dados reais de crescimento, não é possível recomendar número de dias nem storage/day.

Comando entregue:

```bash
php artisan sync:retention ORGANIZATION_ID
php artisan sync:retention ORGANIZATION_ID --before=YYYY-MM-DD
php artisan sync:retention ORGANIZATION_ID --before=YYYY-MM-DD --purge
```

As duas primeiras formas não excluem dados. A última exige organização existente e data passada explícita, remove apenas um prefixo de IDs e atualiza o watermark na mesma transação. Testes verificam recusa sem data, preservação de registros recentes e atualização do watermark.

Medidas disponíveis: rows/hour, rows/day, contagem total e data mais antiga. Storage/day precisa de snapshots físicos MySQL comparáveis. Nenhum purge foi agendado. Prefixos grandes exigem avaliação de locks, undo e duração antes de operação recorrente.

## CURSOR EXPIRATION

Implementado: cursor anterior ao limite retido recebe `requires_full_sync: true` e cursor de referência. Cursor zero é reservado para inicialização; o navegador inicia solicitando snapshot.

O cliente não avança o cursor ao receber apenas a indicação de expiração. Solicita `full_sync=1`, substitui a fila autorizada, atualiza não lidos e pede a recuperação limitada da conversa ativa. Sem refresh de página.

O snapshot captura seu cursor antes de ler os cards, permitindo buscar mudanças posteriores no próximo incremental. Testes cobrem expiração mesmo sem registros retidos, organização, filtros e limite de página.

## MOBILE

Mantidos chat fullscreen, compositor com safe area, retorno à lista e contexto separado. O contexto passou a mostrar prazos de primeira resposta/resolução e estado atualizado. Histórico mantém o comportamento de novas mensagens e autoscroll conforme posição de leitura.

Preferência `users.new_message_sound` preparada, boolean com default `false`. Não há reprodução automática nem novo recurso sonoro habilitado.

**Não validado em aparelho real nesta execução.** Teclado, mudança de rede, background e rolagem precisam do roteiro operacional.

## MULTISESSION

Testes de permissões e conflitos usam usuários/tenants de fixtures. Testes reais com 2, 4 e 8 sessões e quatro cidades/redes não foram realizados. Autorização de ambiente continua necessária.

## PROVIDER TESTS

Suíte local preservada para Meta/Evolution e pagamentos. Nenhum envio real de texto, imagem, documento, áudio ou reply foi efetuado. Homologação de status, erro e retry real está pendente.

## WORKERS

Revisados os destinos efetivamente usados:

| Função | Fila |
| --- | --- |
| Eventos e envio pelo event engine | events |
| Entrega de automações | automations |
| ProcessAsaasWebhook | payments |
| OCR, análise de IA e retry | default |
| Transcrição | transcriptions, configurável |

Templates de background, payments e transcriptions adicionados. Eventos e automações passaram a usar caminho PHP 8.3 explícito nos exemplos. São arquivos de implantação, não processos instalados.

Heartbeat de realtime desabilitado no modo AJAX. Readiness opcional adicionada para background, payments e transcriptions, cada qual publicada na conexão/fila correspondente. Revisar tempos de jobs antes de configurar o prazo de expiração do heartbeat.

## RABBITMQ

Preservado. `deployment/production-ajax.env.example` configura RabbitMQ, event engine e workers críticos, sem exigir Reverb. Supervisor deve permanecer para os consumidores assíncronos. Sem alteração de broker, credenciais ou filas operacionais.

## PHP

Validação local com PHP 8.3.30. Exemplos de Supervisor usam `/www/server/php/83/bin/php`. Workflow local já declara PHP 8.3. O CLI padrão da máquina e o PHP-FPM/cron produtivo não foram alterados; padronização operacional ainda precisa ser confirmada.

## BACKUP/RESTORE

Não executado em backup operacional. Procedimento documentado para ambiente separado, checksum, contagem de registros, integridade, anexos, efeitos externos desabilitados e medição de tempo.

RPO, RTO e tempo real de restauração: **não definidos/não medidos**. Não foram inventados valores de recuperação.

## MONITORING

Middleware registra em JSON por chamada:

```text
sync_requests_total
sync_empty_total
sync_changes_total
sync_errors_total
sync_duration_ms
sync_db_duration_ms
sync_response_bytes
sync_query_count
```

Comando `php artisan sync:metrics --hours=24` agrega contadores e percentis por endpoint. Usa histogramas limitados com resolução explícita, evitando guardar todos os samples na memória. Os percentis do relatório operacional são aproximados pelos buckets; o benchmark local usa percentis exatos de 50 amostras.

Os logs não contêm textos de mensagens, cookies ou SQL. Falha de escrita das métricas não impede a resposta de atendimento. Custo de escrita em disco e centralização de múltiplos nós devem entrar no teste de carga.

Provider errors e queue lag ainda dependem dos logs/heartbeats existentes e de uma solução operacional de coleta e alertas. Monitoramento central completo não foi provisionado.

## UI CLEANUP

Campos escolares nas telas Core agora dependem da feature `school`, resolvida pelo FeatureManager. Legado continua disponível quando explicitamente habilitado na organização. Formulário genérico preserva associações escolares quando os campos são omitidos.

Terminologia de relacionamento foi generalizada. Não foram renomeados dados fornecidos por clientes, como o nome de uma organização escolar.

A navegação ganhou Dashboard com contagens autorizadas de atendimento, além de acessos diretos a Integrações e Equipe. Atendimento, Contatos, Oportunidades, Automações, Relatórios e Configurações mantêm seus controles de permissão; dashboard e oportunidades respeitam o FeatureManager. A validação visual da organização final ainda depende de homologação.

## OPPORTUNITIES

- Lista paginada e detalhe com histórico de atividades.
- Links entre kanban, lista e detalhe.
- Drag & drop com persistência AJAX e reversão visual em erro.
- Select de etapa preservado como alternativa para teclado/mobile.
- Atualização transacional com lock e comparação da etapa esperada; conflito retorna 409.
- Movimentação idêntica não duplica atividade.
- Histórico e auditoria do serviço existente preservados.
- Bloqueio de viewer, tenant e etapa de outro pipeline.
- Conversa → oportunidade verifica também acesso à conversa.
- Rotas do módulo protegidas pela feature `opportunities`.

Em timeout de rede, o servidor pode ter persistido mesmo sem confirmação ao cliente; a interface orienta atualizar o quadro antes de repetir. Homologação real do drag & drop e concorrência continua pendente.

## FELIMEET BOUNDARY

Sem integração funcional adicional. Contratos, adapter, DTOs, configuração e boundary existentes preservados. Nenhum LiveKit/TURN foi introduzido.

## PRODUCTION READINESS

Validações locais concluídas:

- Suíte completa: **448 testes, 2.434 asserções, zero falhas**.
- Após os últimos ajustes de Dashboard, rotas e preservação do legado: **94 testes focados, 524 asserções, zero falhas**. Essa revalidação tem sobreposição com a suíte completa; não somar como testes distintos.
- Coordenador JavaScript: **4 testes aprovados**.
- Build Vite: aprovado.
- Pint global: aprovado.
- CI local preparado para executar também os testes JavaScript.

O status do CI remoto não foi consultado. Alterações permanecem locais, sem commit/push/deploy nesta execução. A migration aditiva deve ser aplicada antes de servir o novo endpoint; ainda não foi aplicada em ambiente operacional.

### Critérios de aceite

| Critério | Estado |
| --- | --- |
| Polling validado sob carga real | Pendente — roteiro entregue |
| Queries analisadas no MySQL com EXPLAIN | Pendente — SQL entregue |
| Cursor expiration | Implementado e testado localmente |
| Retenção proposta com dados reais | Pendente — coleta/purge preparados |
| Mobile em aparelho real | Pendente |
| Duas ou mais sessões reais | Pendente |
| UI genérica sem identidade escolar evidente | Parcial — fields condicionados; revisão visual pendente |
| Providers reais | Pendente |
| PHP 8.3 padronizado em todos os processos | Parcial — local validado e templates entregues |
| Workers definidos | Mapeamento e templates entregues; instalação pendente |
| Backup/restore | Pendente — procedimento entregue |
| Monitoramento AJAX | Disponível localmente; coleta operacional pendente |
| Rollback documentado | Sim |
| Suíte verde | Sim, local |
| CI verde | Não verificado remotamente |

## RISCOS RESTANTES

1. Não há prova de capacidade para 200 operadores em PHP-FPM/MySQL.
2. Snapshot com filtros raros, autorização e mensagens observadas precisam de medição com volume.
3. Logs por polling consomem disco/I/O; percentis centrais exigem coleta de todos os nós.
4. Purge grande precisa de janela operacional e avaliação de locks; retenção não foi escolhida.
5. Ordem de commit de transações concorrentes deve entrar nos testes de cursor e consistência MySQL.
6. Validação mobile, multiusuário, redes e provedores depende de ambiente autorizado.
7. Restore, RPO/RTO e rollback operacional ainda não foram exercitados.
8. A phase não pode ser declarada concluída antes desses critérios externos.

Roteiro detalhado: [Homologação e operação](operations/phase25-homologacao.md).
