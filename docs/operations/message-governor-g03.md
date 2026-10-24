# G0.3 — consolidação local do release Message Governor

Data de referência: 24/10/2026, America/Sao_Paulo. Preparação concluída localmente; publicação e ativação não executadas. Branch `codex/message-governor-g03`, worktree `C:\Users\Augusto\.codex\worktrees\message-governor-g03\etec-pro`. O SHA de código validado é `7f8b6acaec2c73396faf489396f812b025d7b07e`; o commit seguinte acrescenta somente este relatório e seu inventário. Para identificar o pacote final com esses documentos, usar o HEAD da branch e o SHA do nome do artefato. Não há merge/push/PR nem acionamento do workflow remoto.

## Base e histórico

`git ls-remote origin refs/heads/main` confirmou `c53cfe7f686295b3263faff3def5b92e68762c27`, igual à referência local origin/main, no início e no fechamento da auditoria. Esse commit é ancestral do release, portanto não houve cherry-pick, conflito ou substituição de alterações mais recentes. Scheduling, revogação de entitlement, customer-link e o hotfix de pagamento PR #20 já pertencem à base e foram preservados. O checkout original continua na branch conversation-follow-up-infinite-list com suas alterações anteriores.

| Fase | Commits locais incorporados | Resultado |
| --- | --- | --- |
| G0.1 | `6e4ba51`, `b32204f`, `e78b666` | Intenções persistidas, envio canônico, produtores e cobertura |
| G0.2-A | `807ae5e`, `bc665ff` | Escopos tenant/instância/política e alteração auditada |
| G0.2-B | `4d149a1`, `d83a870` | Reserva atômica e prova multiprocesso MySQL |
| G0.2-C | `d9fdda5` | Falhas de avaliação, recuperação e resultado externo incerto |
| G0.2-D | `ade00a2` | Classificação confiável, precedência e exceções restritas |
| G0.2-E | `6effd7e` | Identidade contextual de menus/saudações e invalidação de pendências |
| G0.3 | `7f8b6ac` + commit documental de fechamento | Preparação do release, ajustes de segurança/consulta, CI e runbook |

A G0.3 só iniciou após G0.2-E implementada, regressão/focados/MySQL aprovados, worktree limpo e commit criado. Nenhum P0 conhecido da implementação local permanecia nessa passagem. O relatório E documenta seus próprios números e a lacuna anterior do menu no primeiro contato novo.

## Diff consolidado e limites

O inventário completo está em `message-governor-g03-diff.md`. A base de código antes dos dois documentos de fechamento contém 91 arquivos, 8.151 inserções e 882 remoções em relação à main. Inclui implementação, migrations, testes e documentação de todas as fases, não apenas G0.3. `git diff --check` está limpo.

Foram excluídos os follow controllers/model/migration, follow/navigation/infinite-list e CSS/Blade não relacionados do checkout original; não foram transportadas cópias antigas de scheduling ou do hotfix DepartmentSettingsController. MASTER_PLAN, contratos comerciais ERPRO, composer.lock, package-lock.json, workflow e scripts reais de deploy não foram alterados. Nenhum .env real, chave, certificado, arquivo temporário ou dump pertence ao diff.

G0.3 corrigiu 18 arquivos herdados que falhavam no Pint exigido pelo workflow (formatação/imports/braces). Dois achados de release também foram corrigidos: a procura de duplicata não exige mais o maior ID, evitando a escolha de um índice que varria a instância inteira; e o caminho síncrono não repete um evento já completed/failed, nem permite que catches genéricos dos produtores substituam evaluation_failed ou incerteza durável. Não foi criada funcionalidade de atendimento, nova política ou nova migration.

## Matriz outbound consolidada

O caminho auditado é produtor → OutboundIntentService → mensagem persistida/evento durável → OutboundDispatchService → Governor → OutboundMessageSender → adapter. O modo síncrono reutiliza as mesmas fronteiras. A matriz detalhada de prioridade/exceções está em G0.2-D; as famílias de menu estão em G0.2-E.

| Produtor | Classificação / destino | Caminho e observação |
| --- | --- | --- |
| ConversationMessageController e ações humanas de conversa | human/conversation, cliente | Texto, mídia, citação e retry pelo caminho canônico, com autorização e idempotência |
| ConversationController: encerramento/transferência cliente | system/status ou routing | Confirmação de fechamento identificada; avisos de transferência preservados |
| TicketController | system/status | Mensagem operacional canônica |
| AutoReplyService | bot/conversation | Cooldown legado/canônico, precedência e identidade contextual |
| DepartmentSelectionService | automation/routing | Menu dinâmico canônico, confirmação e mensagem inicial distintas |
| InternalServiceFlowService | automation/routing ou conversation | Menus internos, departamento/chamado e mensagens existentes |
| SalesMenuService | automation/conversation ou status | Navegação comercial, recuperação legítima de opções e status |
| PaymentFlowService | automation/transactional | Exceção só para cobranças/confirmacões reconhecidas e QR/comprovante interno; prompts não ganham dispensa universal |
| EventSalesFlowService | automation/conversation, ramo transactional existente | Menus por contexto; reservas/carrinho/pagamento não são removidos genericamente |
| EventCartService | system/notification ou status | Expiração/cancelamento e avisos operacionais |
| ActionRegistry | automation/conversation | Ações internas pelo contrato de intenção |
| IntegrationCommandController / n8n | integration/conversation/normal | Tenant, feature, permissões, instância e Idempotency-Key; sem poder elevar classificação |
| MeetingManager | Resposta humana com referência FeliMeet | Domínio de reunião continua separado; convite pelo caminho canônico |
| Agendamento ERPRO | Resposta da API para o atendente | Nenhum novo produtor WhatsApp automático foi inventado |
| TransferNotificationService | Destino: usuários/responsáveis internos | Exceção operacional direta já documentada; horários/configuração existentes. Não usa conversa do cliente como destino para notificação interna |
| WhatsappInstanceController: teste administrativo | Número informado pelo operador | Exceção direta de diagnóstico existente; fora das políticas de conversa |
| OutboundMessageRetryService | Mesma intenção do cliente | Agora reusa intenção/dispatch; a allowlist arquitetural legada não significa que ainda envia direto |

`OutboundProviderBoundaryTest` e busca de chamadas/dependências diretas confirmam as fronteiras; as exceções operacionais continuam explícitas. Meta/Evolution usam os adapters existentes, sem alteração de contrato ou chamada real nesta execução. Não há produtor real high/critical encontrado. Notificações internas diretas ainda não recebem deduplicação do Governor; não declarar cobertura universal de qualquer WhatsApp da plataforma.

## Contratos, OFF e recuperação

OFF/SHADOW/ENFORCE e kill switches foram preservados. Valores ausentes/restritivos e tetos são resolvidos a cada avaliação; mensagens guardam configuração, motivo/versão e exceção/contexto quando aplicável. Claim/idempotência, autorização/licença e validação de provider continuam em OFF. OFF também não desfaz a nova validação HTTP 422 de campos externos, a geração de identidade contextual, nem a alteração na ordem de persistência das três flags internas. O cooldown legado permanece disponível. O pipeline foi testado com Governor OFF, incluindo envio humano e controles de acesso; não se presume equivalência de código só pelo flag.

G0.2-C continua diferenciando falha de avaliação de desligamento. Mensagens incertas permanecem sending e não recebem retry automático. A correção G0.3 do wrapper síncrono preserva esses marcadores; um evento já executado não consome outra tentativa na mesma solicitação. Uma exceção de avaliação/falha de persistência exige recuperação sob guardas; não se faz SQL em massa para pending. A revalidação HP/contexto acontece antes do adapter, mas ainda existe janela residual entre essa leitura e a entrada externa.

O guia n8n foi atualizado: priority/source/purpose e flags de dispensa são proibidos com valor; 202 é persistência, não entrega; suppressed é resultado terminal a respeitar, sem nova chave para contornar. Não há exportação dos workflows ativos no repositório. Nenhuma consulta/mudança ao n8n real ocorreu; revisão desses nós é gate de publicação. Prevenção completa de loops continua sendo evidência operacional pendente.

## Banco e desempenho

Somente duas migrations aditivas, herdadas de G0.1. A primeira adiciona classificação/decisão nullable e índice organization/conversation/governor_status. A segunda depende de governed_at e adiciona idempotency_key/fingerprint nullable, send_attempts default 0, last_send_attempt_at, unique `(organization_id, whatsapp_instance_id, idempotency_key)` e índice `(organization_id, whatsapp_instance_id, deduplication_fingerprint, created_at)`.

`MessageGovernorReleaseMySqlTest` recusa schema existente e exige opt-in + prefixo de banco descartável. O ensaio criou a cadeia anterior, inseriu 100 mil mensagens sintéticas (50 conversas, corpo de 200 bytes, inbound/outbound e sent/failed) e só então aplicou as duas migrations, separadamente. Conferiu contagem e soma de conteúdo, NULLs existentes, tentativas default, gravação sem novas colunas pelo contrato antigo, múltiplos NULLs, unicidade por instância, definição dos índices e reexecução sem novas migrations. O teste não carrega banco/backup real.

Execução final do schema probe: **1 teste aprovado, 44 assertions**. Migrations: 436,53 ms e 523,88 ms; dados anteriores preservados. EXPLAIN da consulta **real da política** escolheu conv_msg_dedup_lookup_idx; p50 0,331 ms, p95 0,410 ms em 20 amostras locais. Antes de remover ORDER BY id DESC, EXPLAIN ANALYZE mostrou aproximadamente 99.052 linhas percorridas e 182 ms num caso; sem ordenação, cerca de duas linhas do índice e 0,09 ms nesse mesmo diagnóstico. Qualquer equivalente basta à decisão; o duplicate_of_message_id agora pode ser qualquer registro equivalente, sem promessa de ser o mais recente.

Não se mediram metadata locks concorrentes, milhões de linhas, hardware remoto ou distribuição real do cliente. Os tempos não são previsão de ALTER ou capacidade de produção. Schema aditivo admite escritores antigos que omitem as novas colunas, mas isso não comprova convivência segura de versões de workers. O runbook exige quiescência, troca integral e rollback de código sem down migrations. DDL parcial dentro de uma migration exige inspeção, não replay cego.

## Validação final local

| Verificação | Resultado |
| --- | --- |
| Regressão PHP 8.3 / SQLite memória | 783 aprovados; 3 opt-in ignorados; 4.260 assertions |
| Focados Governor + webhooks + eventos | 164 aprovados; 3 opt-in ignorados; 899 assertions |
| MySQL multiprocesso, G0.2-B/E | 2 aprovados; 53 assertions; uma chamada fake para menus equivalentes criados por dois workers, uma para duas intenções equivalentes e duas para conversas distintas |
| MySQL schema incremental sintético | 1 aprovado; 44 assertions; 100 mil linhas preservadas |
| Pint em todo diff PHP do release | Aprovado; a falha de formatação herdada foi corrigida |
| Lint PHP | 79 arquivos aprovados |
| Composer validate strict / lock / no-dev | Aprovados; instalação limpa no pacote, platform requirements e package discovery aprovados |
| Node 22.22.0 / JavaScript | 9 testes aprovados |
| npm ci + Vite em extração limpa | Aprovados com dependências do lock; assets finais vêm dessa instalação limpa |
| Scripts de release | bash -n aprovado; nenhum script remoto executado |
| Testes Python de permissões POSIX | 4 erros de plataforma no Windows: sem os.getuid e privilégio de symlink; gate Linux/CI ainda obrigatório, sem alterar/ignorar os testes |
| Bootstrap do pacote sem dev deps | Comandos do Governor/health disponíveis; artisan optimize gerou config/events/routes/views no ambiente local descartável |
| Diff / segredos / arquivos temporários | diff check aprovado; nenhum .env real/chave/dump/cache gerado no conjunto de alterações |

Não houve falha funcional PHP preexistente na regressão da base E. As falhas dos primeiros ensaios foram corrigidas: fixture MySQL sem base_url/api_key, expectativa de índice que expôs o plano custoso e wrapper síncrono que substituía a retenção. Os quatro erros POSIX são limitação do host Windows, não foram transformados em sucesso ou skip artificial.

Benchmark multiprocesso final: menu contextual winner 82,32 ms / loser 48,78 ms; resolução p95 1,567 ms; dispatch sem colisão p95 28,242 ms e colisão p95 7,992 ms. São medições locais com provider fake, sem latência de rede/serviços de produção.

## Artefato e operação

Foi reproduzido localmente o empacotamento do workflow: git archive do SHA, assets gerados com lock, tar sem storage/.env/vendor/node_modules/.git/archives legados, conferência de caminhos e checksum SHA-256. A extração de validação instalou 101 dependências Composer sem dev do lock, npm ci com Node 22 e inicializou/otimizou a aplicação com configuração de teste. O pacote final é criado do HEAD documental; o caminho e checksum são entregues junto ao relatório final, fora do Git. Não contém os caches/APP_KEY de teste da extração.

O workflow main.yml foi auditado e mantido: testes/artefato em PR; publicação automática após push em main, ambiente Prod. Não foi disparado nem foi confirmada a configuração atual de aprovação desse ambiente. Não usar push/merge como teste de CI. O runbook preparado em `message-governor-g03-runbook.md` especifica janela OFF, backup/restore, pause de requests/scheduler/workers, prepare-only, troca atômica, ativação integral, gates, rollback, recuperação de incerteza e OFF → SHADOW → ENFORCE por política. Inclui checks passivos separados de mensagens reais e critérios objetivos de incidente.

A aplicação em manutenção permite live/ready, mas a identificação release não está na lista de exceções. Por isso o procedimento controlado retira manutenção após a troca integral e antes dos gates HTTP; não se promete que o deploy automático padrão sozinho resolva o corte de workers. O executor e os caminhos de produção não foram modificados.

## Riscos e recomendação

Não há P0 conhecido da implementação local após os ajustes e testes. **Publicação permanece NO-GO nesta fase**: CI/permissões Linux ainda sem resultado deste SHA, backup/restauração atuais e espaço/locks sem verificação, controle do job automático e parada integral dos workers sem confirmação operacional, workflows n8n em execução sem revisão. A matriz P0/P1/P2 e os critérios de liberação estão no runbook.

Ausência de staging é risco operacional conhecido por decisão do usuário. Provider real, broker/Redis/FPM/cron e volume do cliente não foram homologados. A lacuna do menu no primeiro contato novo é P1 quando esse percurso for exigido; sua correção é tarefa própria de ciclo de vida, sem APC. Dashboard, novas famílias, critérios avançados de atendimento e APC ficam adiados.

Recomendação objetiva: a G0.3 está preparada para revisão e autorização separada da **G0.4 com publicação inicial OFF**, condicionada ao fechamento dos gates P0 e à confirmação dos contratos/risco P1 aplicáveis. Não autorizar ENFORCE junto com o deploy. Todos os worktrees anteriores foram preservados; G0.2-E, D e G0.3 ficam com commits locais e árvore limpa ao encerrar. Nenhuma mudança de produção, provider real, push, PR, merge, ativação ou APC foi executada.
