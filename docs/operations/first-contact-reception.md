# Recepção mínima no primeiro contato — entrega local

Referência: 24/10/2026. Base exata: G0.3 `9e76955d4854c221e411c46119228f4db19a49a0` (código G0.3 `7f8b6acaec2c73396faf489396f812b025d7b07e`). Branch `codex/first-contact-reception`, worktree `C:\Users\Augusto\.codex\worktrees\first-contact-reception\etec-pro`. O SHA desta entrega é o commit que contém este documento; nome do pacote e manifesto externo registram o SHA completo/checksum sem autorreferência circular.

**Somente correção local autorizada. Nenhuma ação em produção, push, PR, deploy ou ativação de políticas. G0.4-B não iniciada.** Relatórios G0.4-A/A.1 e todos os outros worktrees preservados; seus gates operacionais continuam separados desta correção.

## Diagnóstico reproduzido antes de alterar serviços

Foi criado e executado `FirstContactReceptionTest::test_new_contact_initializes_dynamic_reception_without_sending_during_creation` sobre a G0.3. Resultado RED: **1 teste / 1 assertion, failed asserting false is true** para awaiting_department_selection. A conversa externa nova recebia apenas channelMetadata; o selector retornava false por não encontrar awaiting. A reabertura inbound <=24h já inicializava a seleção. Não era falta de menu/renderer nem configuração de Governor.

Referências analisadas: MASTER_PLAN, G0.3/runbook, G0.4-A/A.1, ConversationService, DepartmentSelectionService, IncomingMessageProcessor, AutomationSettingsService, OutboundIntentService/Dispatch/Sender, identidade contextual, entitlements e testes de webhook/Governor/MySQL. Recuperação/reimplementação de menu não foi necessária: renderer e serviços já existiam.

## Mudança restrita e elegibilidade

`ConversationService::createIncomingConversation` reutiliza AutomationSettingsService, valida contato/tenant e acrescenta awaiting + um UUID persistido `department_selection_reception_cycle`, **sem gerar mensagem**. Só ocorre quando:

- instância ativa e entitlement conversations permitido pelo mecanismo existente;
- motor `internal` (inclusive default existente), sem atalho interno;
- reopen_department_menu_enabled habilitado e pelo menos um departamento ativo/is_public_entry do tenant;
- departamento default não é entrada configurada de pagamentos/venda de eventos; keyword routing não está habilitado.

Os últimos filtros são conservadores: preservam entradas comerciais e roteamento automático já existentes, em vez de inserir um menu à frente delas. Não exigem desligar pagamentos em departamentos de destino para que eles apareçam no menu público de uma recepção comum. Motor externo/n8n não ganha estado de seleção local. Não se mudou licenciamento/RBAC/configuração real. Organizações sem departamentos públicos ou com menu desabilitado continuam no caminho anterior.

DepartmentSelectionService continua montando conteúdo, ordem e opções dinâmicos. Seleção válida, inválida, confirmação, mensagem inicial e transição para comércio reutilizam os handlers atuais. Após entrega do menu, uma resposta inválida continua sendo reapresentação legítima, não é absorvida indefinidamente pela chave inicial. Se opções mudarem com menu pendente, usa-se a identidade contextual existente para permitir a apresentação atualizada sem reexecutar um resultado incerto.

Uma falha de regressão mostrou que o novo return do menu impediria a notificação de chegada antes feita no fim do processador. Foi preservada por chamada condicional à rotina já existente somente no primeiro prompt de recepção. **A ordem dos handlers não mudou**. O return existente do selector impede enviar também o auto-reply genérico.

Reaberturas não recebem este UUID inicial; o marcador é removido na sanitização de reabertura/seleção. Nova conversa após >24h recebe outro ciclo. Conversa aberta mantém seu estado, sem reinicialização. Fluxo interno e atalhos mantêm prioridade. A reabertura pelo painel preserva a lógica anterior, sem aproveitar a identidade da recepção nova.

## Idempotência e segurança

Chave lógica:

```text
department-reception:{organization_id}:{instance_id}:{conversation_id}:{reception_cycle_uuid}
```

OutboundIntentService transforma a chave no formato existente `application:SHA256(chave)`. Não usa inbound_message_id. A constraint existente `(organization_id, whatsapp_instance_id, idempotency_key)` resolve a disputa de criação: os dois produtores recebem a mesma mensagem. Apenas quem a criou solicita seu dispatch; reencontrar a intenção inicial **não** chama request de novo nem zera governor_failure, status, tentativas ou resultado de provider. Nenhuma migration nova.

Pipeline preservado: intenção canônica → domain event → dispatch → Governor → sender/claim → adapter. Em OFF, a unicidade da intenção e o claim continuam ativos, sem depender de supressão por política. O UUID não é uma quarta policy, nem APC/coalescing.

Atualização de prompted_at usa uma transação curta com lock da conversa e leitura fresca para não sobrescrever seleção/reabertura concorrente; **provider/dispatch não executa dentro desse lock**. O caminho antigo de reabertura, sem UUID, permanece independente.

Enquanto o menu inicial está pending, evaluation_failed, failed ou sending/uncertain, inbounds não numéricos subsequentes não o substituem por novos prompts equivalentes. Não há retry automático causado por inbound. Uma intenção terminal legítima/confirmada e a navegação por resposta inválida continuam distintas. Falha pré-provider segue a recuperação canônica guardada; delivery_uncertain permanece em reconciliação individual, sem nova chave e sem retry cego.

## Arquivos comparados com a G0.3

| Arquivo | Alteração |
| --- | --- |
| app/Services/WhatsApp/ConversationService.php | Inicialização elegível, resolver existente, isolamento contato/canal e limpeza do ciclo |
| app/Services/WhatsApp/DepartmentSelectionService.php | Identidade inicial, reutilização createOnce, guardas de recuperação e metadata lock curto |
| app/Services/Messaging/IncomingMessageProcessor.php | Preservar notificação existente quando novo menu trata a chegada; sem reordenar handlers |
| tests/Feature/FirstContactReceptionTest.php | 12 testes de recepção/integração, provider fake |
| tests/Feature/FirstContactReceptionMySqlTest.php | Opt-in descartável, dois processos reais em três modos |
| tests/Support/mysql_reception_worker.php | Barreira de snapshots independentes e probe do provider fake |
| tests/Feature/MessageGovernorContextualMenusTest.php | Atualizar caracterização da lacuna agora corrigida |
| tests/Feature/EvolutionGoWebhookTest.php | Novo menu esperado; fixtures específicas de auto-reply desabilitam explicitamente o menu |
| docs/operations/first-contact-reception.md | Este relatório |

Sem novos endpoints, migrations, tabelas de aplicação, settings de produção ou policies. As tabelas reception_worker_barrier/provider_probe existem só no schema de teste descartável. Os assets são gerados por build locked; não houve edição funcional de CSS/JavaScript. O hash CSS pode mudar porque o scanner de utilities considera fontes/testes; o manifest do novo pacote é a referência, não o hash antigo G0.3.

## Resultados de validação

| Verificação | Resultado |
| --- | --- |
| Reprodução anterior | RED confirmado antes da correção |
| PHP 8.3 / SQLite, suíte completa | **795 passaram, 4 opt-ins ignorados, 4.330 assertions** |
| Novos testes de recepção | **12 passaram, 70 assertions** |
| MySQL 8.4.3, corrida de recepção | **1 passou, 28 assertions**, dois workers em OFF/SHADOW/ENFORCE |
| Regressão MySQL atômica do Governor | **2 passaram, 53 assertions** |
| Schema incremental MySQL | **1 passou, 44 assertions**, 100 mil mensagens sintéticas preservadas |
| JavaScript / Node 22.22.0 | **9 passaram** |
| npm ci / Vite | Aprovados com package-lock; build executado novamente na fonte limpa do pacote |
| Pint / lint PHP | Oito arquivos PHP alterados aprovados |
| Composer | validate --strict e check-platform-reqs aprovados; instalação do lock verificada |
| Release scripts / diff | bash -n e diff check aprovados |

Os quatro opt-ins da suíte SQLite foram executados separadamente nos schemas MySQL sintéticos: corrida nova (1), corrida Governor anterior (2), ensaio schema (1). Não foram silenciados para obter verde. Os testes POSIX de permissões não foram reexecutados no Windows; permanecem separados do novo patch, com evidência Linux histórica registrada na G0.4-A.1. Não há CI remoto do novo SHA nem validação de provider/infraestrutura produtivos.

Cobertura inclui menu on/off/sem público, entitlement negado, motor externo, atalhos e fluxo interno, ordem/visibilidade pública, ausência de auto-reply redundante, conversa aberta, reaberturas <=24h/>24h e painel, escolha válida/inválida, webhook duplicado real pelo endpoint, quatro inbounds em fila, produtores com snapshot antigo, OFF/SHADOW/ENFORCE, tenants/instâncias e recusa de contato estrangeiro, mudança de opções, avaliação pré-provider falha e outcome incerto. Regressão completa também mantém pagamentos, eventos, vendas, keyword routing e contratos de integração.

Evidência específica de concorrência, extraída do ensaio (mesmo resultado em cada modo):

```json
{"mode":"off","workers":2,"inbounds":2,"outbound_intents":1,"fake_provider_calls":1}
{"mode":"shadow","workers":2,"inbounds":2,"outbound_intents":1,"fake_provider_calls":1}
{"mode":"enforce","workers":2,"inbounds":2,"outbound_intents":1,"fake_provider_calls":1}
```

Os workers carregam snapshots não apresentados antes de uma barreira persistida, usam conexões/processos independentes e invocam DepartmentSelectionService real. Probe registra cada chamada fake. Assertions exigem uma mensagem outbound sent, dois inbounds preservados e uma chamada. Não há chamada real à Meta/Evolution.

MySQL foi inicializado neste trabalho, vinculado apenas a **127.0.0.1:3351**, em diretório TEMP `felitalk-reception-mysql-*`; sem dados/credenciais reais. Schema de recepção foi recriado somente entre ensaios, após confirmar porta/datadir e seu conteúdo sintético. Outros bancos/worktrees não foram alterados. Processo de teste encerrado graciosamente ao fim; os dados sintéticos temporários foram preservados, sem remoção recursiva.

## Reprodução e pacote

PHP explícito: `C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`; Node `C:\laragon\bin\nodejs\node-v22\node.exe`. Usar APP_KEY somente de teste, sem `.env` produtivo.

```text
php artisan test --compact
node --test tests/js/conversation-sync.test.js tests/js/meta-embedded-signup.test.cjs
php vendor/bin/pint --test [oito arquivos PHP listados acima]
composer validate --strict
composer check-platform-reqs
npm ci --no-audit --no-fund
npm run build
git diff 9e76955d4854c221e411c46119228f4db19a49a0 HEAD --check
```

MySQL opt-in: servidor/schema novos, host loopback, APP_ENV=testing, DB_CONNECTION=mysql, cache array, queue sync, broadcast null, credenciais exclusivamente sintéticas. `RECEPTION_MYSQL_CONCURRENCY=1`, DB_DATABASE=felitalk_reception_test, filtro FirstContactReceptionMySqlTest; o teste recusa schema com migrations preexistentes. Os workers também conferem esse nome/opt-in. Os dois ensaios anteriores exigem os opt-ins e nomes de schema documentados em suas classes. Não executar contra schema compartilhado.

Pacote: exportar **git archive do commit local**, instalar npm do lock/build em extração limpa, adicionar apenas public/build gerado e gerar tar GNU com ordenação por nome, owner/group 0 e mtime fixo no timestamp do commit, seguido de gzip -n. Excluir storage, .env, vendor, node_modules e `felitalk-*.tar.gz` legados. Preservar .env.example, composer.lock e package-lock. Repetir empacotamento da mesma fonte/assets deve produzir o mesmo SHA-256. Não copiar vendor/cache/configuração real do worktree para o pacote.

Manifesto externo acompanha o `.tar.gz`: SHA final do commit, base G0.3, checksum/tamanho, build e evidência de repetição. O pacote tem a nova identidade; o checksum antigo G0.3 **não se aplica**. Reprodutibilidade do contêiner foi verificada sobre o mesmo build locked; não se promete igualdade binária de build entre plataformas/toolchains diferentes.

## Riscos residuais e encerramento

1. Concorrência comprovada é de apresentação na **mesma conversa/ciclo já persistidos**. Corrida anterior de criação de duas conversas distintas para o mesmo contato/canal não foi redesenhada; não se deduplica entre conversas por engano.
2. Crash entre persistir intenção e registrar send_requested pode deixar intenção inicial órfã. Outro inbound não inventa chave nova nem reenvia: exige inspeção da intenção/evento original e recuperação pré-provider explicitamente autorizada. Essa limitação do produtor/outbox não foi ocultada com retry automático.
3. Respostas inválidas **depois da entrega** continuam legítimas. Em OFF/SHADOW não se promete eliminar todos os menus de navegação equivalentes; a garantia nova refere-se à primeira intenção do ciclo e à rajada enquanto ela está pendente, não à ativação implícita de uma policy.
4. Recepção comercial/eventos/keyword existente não foi interceptada. Alterar esse contrato para obrigar menu departamental em todas as entradas exige decisão própria; não pertence a este patch mínimo.
5. Não houve teste visual ou entrega física no provider. Os gates operacionais de backup, workflow/concorrência de deploy, cron/workers, banco/locks, OFF e n8n continuam exigindo evidência/autorizações da G0.4-A.1. Esta correção **não concede GO para produção**.

Correção mínima encerrada após commit/pacote/relatório locais. Próxima etapa recomendada: revisar o diff e atualizar o candidato nos gates de produção, sem executar G0.4-B automaticamente. Nenhum APC, novo construtor de automação ou outro domínio foi iniciado.
