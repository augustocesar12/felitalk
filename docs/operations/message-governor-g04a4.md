# G0.4-A.4 — Reconciliação com a main

Integração isolada: `codex/governor-g04a4`. Bases congeladas:

- Governor: `f672ef74af7bcb0af862ada33ab918f3e9b510e9`.
- Main: `56171cd9dc102808b8b743ff8d14ecdceb06cc38`.
- Base comum: `c53cfe7f686295b3263faff3def5b92e68762c27`.

O SHA final, resultados executados, artefato, manifesto e checksum ficam no
manifesto externo da candidata. Este registro complementa G0.3/G0.4-A.3;
não autoriza merge, publicação ou ativação.

## Conflitos e contratos preservados

| Área | Conflito | Resolução |
| --- | --- | --- |
| ConversationController: início pelo painel | textual | Mantida a intenção canônica e leitura do status persistido. A identificação Meta/Evolution da falha foi preservada no sender. |
| ConversationController: encerramento | textual | Mantidos intenção, classificação e retry central; não restaurado o envio direto do controller. |
| ConversationController: aviso de transferência | textual | Mantidos intenção de routing, contexto e evento de falha. |
| EvolutionGoWebhookController | semântico, merge textual automático | Mantidos o guard de canal removido e a sincronização de conexão da main, junto da transação inbound com até três tentativas e sanitização PDO do Governor. |
| Serviços de canais/onboarding | revisão de contrato | Preservados integralmente os arquivos da main listados abaixo. |

Preservados da main: WhatsAppCloudApiService, MetaEmbeddedSignupService,
EvolutionGoConnectionStateService, WhatsappInstance, WhatsappInstanceController,
WhatsAppOnboardingController, MetaWhatsAppOnboardingController,
EnsureOrganizationTenant e OnboardingManager. Nenhuma alteração em licenças,
entitlements, dados de tenants, credenciais ou MASTER_PLAN.

O sender adiciona apenas um texto seguro de identificação do provider às
recusas confirmadas. Não inclui corpo bruto do provider. Falhas pré-provider,
transitórias e `delivery_uncertain` mantêm sua classificação e recuperação.

A identidade observada para exibição não substitui o telefone histórico do
canal. A resolução serializada continua por contato/organização, usa leituras
correntes e mantém equivalência de canal. Foram acrescentados seis cenários
HTTP (RR/RC × OFF/SHADOW/ENFORCE) aos 56 existentes para verificar essa combinação
com dois workers, um histórico, um ciclo de menu e provider fake fora da transação.

Nenhuma migration ou endpoint novo nesta reconciliação. Permanecem as duas
migrations anteriores do Governor, ainda não aplicadas na produção observada.

Validação local da árvore integrada: 859 testes PHP aprovados, 4.867 assertions;
cinco opt-ins MySQL executados separadamente. Matriz HTTP: 62 cenários,
683 assertions. Recepção em dois workers: 28 assertions; concorrência do
Governor: 61 assertions. JavaScript: 21 testes; build, Composer install/validate/
platform requirements, Pint, lint e diff check aprovados. A evidência final
do ensaio de schema, Linux e MariaDB consta no manifesto externo.

## CI e limite de publicação

O workflow de produção permanece inalterado: push em main pode publicar;
pull request executa testes e pula deploy. A atualização autorizada é somente
fast-forward da branch `codex/governor-g04a3` do PR #21, que permanece draft.
O workflow isolado valida o SHA exato do head com permissões contents:read,
MySQL 8.4 e MariaDB 10.11.16 sintéticos, sem environment Prod ou secrets.
Ele também passa a executar todos os testes JavaScript e platform requirements.

## Intenções sem evento e recuperação

Detectar outbound pendente antigo sem evento `message.send_requested` vinculado
ao mesmo tenant, conversa e `payload.message_id`; conferir também a chave
`send:<message_id>:<retry_count>`, eventos arquivados, histórico, tentativas,
external ID, horários e logs correlacionados. A ausência isolada de evento não
prova ausência de envio.

Somente após comprovar `send_attempts=0`, nenhum external ID, nenhum sinal de
incerteza/reconciliação, nenhuma avaliação falha/esgotada, nenhum retry anterior
e ausência de passagem pelo provider, propor recuperação
individual da mensagem original pelo OutboundIntentService::request, com tenant
explícito e a mesma chave. Revalidar o contexto atual; um menu obsoleto pode ser
suprimido. Não criar mensagem ou chave nova. Isso é ação mutante e requer janela
e autorização próprias; não foi executada nesta fase.

Uma futura rotina assistida deve revalidar mensagem/evento sob lock e contexto
exclusivo, manter event engine assíncrono e despacho somente após commit.
Não chamar o caminho síncrono de request dentro de uma transação: ele pode
entrar no sender antes do commit. Evento já persistido sem publicação na fila
é outro caso: o scheduler recupera o evento durável, sem criar nova intenção.

Não há CLI dedicada para intenção órfã. `messaging:resolve` exige evento existente
e falha comprovada de avaliação pré-provider abaixo do limite; não cobre essa
lacuna. `sending`, external ID, tentativas sem prova pré-provider ou
`delivery_uncertain` exigem reconciliação individual com evidência externa.
`messaging:reconcile` registra o resultado sem retransmitir. Não usar retry cego.

## Gates operacionais

Leitura de 26/10/2026: produção aponta para main 56171cd; MariaDB 10.11.16,
REPEATABLE READ; migrations Governor ausentes. Consultas INNODB_TRX e
metadata_locks negadas (1227/1142); não houve tentativa de ampliar privilégios.

| Gate | Estado | Evidência ou pendência |
| --- | --- | --- |
| Identidade das bases | PASS | SHAs remotos e symlink de produção conferidos. |
| Isolamento do CI do PR | PASS | Gatilhos, checkout exato e ausência de deploy no workflow isolado. |
| Backup recuperável | PENDING | Operador informou DB+arquivos às 13:58; restore versionado é de 24/09. Falta evidência atual de recuperação/retensão. |
| Exclusividade de publicação | FAIL | Prod sem protection_rules/deployment_branch_policy; main continua publicando automaticamente. Não alterado. |
| Supervisor e cron | PENDING | Falta configuração efetivamente carregada, scheduler único e mapa de parada graciosa. |
| RabbitMQ/in-flight | PENDING | Conexão e seis filas em consulta passiva PASS, zero ready; unacked e plano de drenagem não comprovados. Zero consumidores registrados não exclui polling. |
| MariaDB/locks/DDL | PENDING | Versão conhecida; faltam leituras privilegiadas e capacidade/janela de DDL. |
| Migrations candidatas | PENDING | Testes descartáveis não autorizam aplicação produtiva. |
| Runtime OFF | PENDING | Sem overrides de escopo nas leituras; flags ausentes no env não comprovam cache efetivo. Validar candidata em FPM/workers na futura janela. |
| n8n ativo | PENDING | Falta inventário dos workflows ativos e seu contrato de idempotência. |
| Intenções órfãs | PENDING | Estratégia revisada; falta ensaio operacional individual autorizado. |

O operador confirmou não dispor das novas coletas. Não foram executados backup,
restore, migration, reinicialização, envio real, publicação ou ativação.

Riscos: P0 publicação concorrente/automática, recuperação não comprovada,
DDL e quiescência/in-flight na primeira janela; P1 runtime OFF e intenções órfãs sem procedimento ensaiado;
P2 capacidade sob alto volume e Meta real não homologada. Evolution é o primeiro
piloto proposto; Meta mantém apenas evidência automatizada nesta fase.

**NO-GO para iniciar execução da G0.4-B** até fechamento dos gates e autorização
separada. Planejamento documental pode continuar; merge/deploy continuam vedados.
