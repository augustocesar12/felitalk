# PR #60 — reconciliação local

Data: 25/11/2026. Candidata: `codex/pr60-reconciled`, worktree `C:\laragon\www\etec-pro-pr60-reconcile`. A publicação da branch para revisão não equivale a merge ou deploy.

## Referências e causa raiz

- Checkout original: `codex/conversation-follow-up-infinite-list`, limpo antes da reconciliação; HEAD `c6f59adda058b89276bb6edc11d18cec1ae32ea4`.
- `origin/main`: `60ad14d6106e8b1e5f12c5b7a825e71b450de471`; `main` local: `623f88d397be3e2e74395ae2ffb08720e32e1ebc`; merge-base: `121953459a3ff1c64d67b229bc4a2726012c5650`.
- `6476476` adicionou acompanhamento e navegação, junto com mudanças extensas em mensageria, Governor, pagamentos, CRM e eventos. Essas mudanças amplas divergem de versões mais recentes na `main`.
- `ea32f51` alterou ordenação do evento de reabertura e visibilidade de cobrança. `git cherry -v origin/main` o marcou como patch equivalente já incorporado.
- `c6f59ad` adicionou recuperação de exclusões, robustez de transferências e POC PagarMe. A `main` já tem recuperação e busca de exclusões em versões posteriores (`e4a08dd`, `60ad14d`); a POC não pertence ao objetivo deste PR.

O merge direto A produziria 44 arquivos conflitantes, inclusive 17 arquivos de mensageria/Governor e testes correspondentes. Estratégia B: partir de `origin/main` e reaplicar somente acompanhamento, filtro pessoal, navegação de mensagem citada e lista infinita. Isso mantém rotas e contratos recentes de agendamentos, eventos, pagamentos, provedores, Governor e pipeline canônico. Nenhuma resolução global `ours`/`theirs` foi usada.

## Inventário dos conflitos do merge simulado

`git merge-tree --write-tree origin/main codex/conversation-follow-up-infinite-list` identificou:

```text
app/Http/Controllers/ConversationController.php
app/Http/Controllers/ConversationMessageController.php
app/Http/Controllers/CustomerAreaController.php
app/Http/Controllers/DashboardController.php
app/Models/ConversationMessage.php
app/Services/Events/EventCartService.php
app/Services/Messaging/ConversationAutomationStateResolver.php
app/Services/Messaging/ConversationCooldownPolicy.php
app/Services/Messaging/ConversationHandoffService.php
app/Services/Messaging/DeterministicMessageGovernor.php
app/Services/Messaging/DispatchSafetyRevalidator.php
app/Services/Messaging/DuplicateSuppressionPolicy.php
app/Services/Messaging/GovernorDecisionRecorder.php
app/Services/Messaging/GovernorEvaluationContext.php
app/Services/Messaging/GovernorPolicyVersion.php
app/Services/Messaging/GovernorReasonCode.php
app/Services/Messaging/GovernorStatus.php
app/Services/Messaging/HumanPrecedencePolicy.php
app/Services/Messaging/OutboundDispatchService.php
app/Services/Messaging/OutboundIntentService.php
app/Services/Messaging/OutboundMessageIntent.php
app/Services/Messaging/OutboundMessageSender.php
app/Services/Messaging/PendingAutomationCancellationService.php
app/Services/Payments/SalesMenuService.php
app/Services/WhatsApp/AutoReplyService.php
app/Services/WhatsApp/ConversationService.php
app/Services/WhatsApp/DepartmentSelectionService.php
config/message_governor.php
docs/customer-area-billing.md
docs/operations/message-governor-rollout.md
resources/views/conversations/deleted.blade.php
resources/views/conversations/partials/workspace-list.blade.php
resources/views/conversations/show.blade.php
resources/views/customer-area/index.blade.php
routes/web.php
tests/Feature/ConversationDeletionTest.php
tests/Feature/CustomerAreaTest.php
tests/Feature/EvolutionGoWebhookTest.php
tests/Feature/MessageGovernorPhaseOneTest.php
tests/Feature/MessageGovernorPhaseThreeATest.php
tests/Feature/MessageGovernorPhaseThreeBTest.php
tests/Feature/MessageGovernorPhaseThreeCTest.php
tests/Feature/MessageGovernorPhaseThreeDTest.php
tests/Feature/MessageGovernorPhaseTwoATest.php
```

## Reaplicado e preservado

- Reaplicados `ConversationFollowController`, `ConversationFollow`, relação `Conversation::follows`, migração `conversation_follows`, duas rotas e controles de acompanhar conversa ou mensagem. O endpoint usa `upsert` com índice único por conversa e usuário, conservando a validação da mensagem visível e da organização.
- A lista da conversa agora abre 20 registros e carrega os seguintes por cursor de `(last_message_at, id)`, com desempate por ID, remoção de duplicatas no DOM, atualização por feed e filtro pessoal. O cursor evita deslocamento de páginas quando uma nova conversa chega entre carregamentos. A navegação para mensagem citada fora da janela abre a conversa com `message_id`.
- A `main` foi preservada nos demais domínios. O contador “Todos” passou a usar todos os atendimentos visíveis, mesmo com filtro pessoal ativo.
- Não reaplicados: versões antigas do Governor, pipeline de mensagens, pagamentos, eventos, agendamentos, exclusões e POC PagarMe do PR. Seus fluxos atuais da `main` permaneceram na candidata.
- Migração nova na candidata: `2026_10_06_000001_create_conversation_follows_table.php`. Endpoints novos: `POST` e `DELETE /conversations/{conversation}/follow`. Nenhum endpoint existente foi removido.

## Validação

- Sintaxe PHP: 14 arquivos alterados ou novos, sem erros. `git diff --check`: passou.
- Acompanhamento e navegação: 5 testes, 44 assertivas, passaram. Inclui filtro por usuário, mensagem de outro tenant, repetição sem duplicar follow, 46 conversas em páginas, chegada concorrente de conversa e navegação para citação antiga.
- Conversas e interface: 128 testes, 834 assertivas, passaram. Reexecução de interface e acompanhamento após o ajuste de contador: 110 testes, 723 assertivas, passaram.
- Message Governor: 91 testes, 444 assertivas, passaram.
- Tenant, pagamentos, eventos e agendamentos: 107 testes, 633 assertivas, passaram.
- JavaScript `conversation-sync.test.js`: 8 testes passaram. `npm run build`: passou. Migrations aplicadas em SQLite local sintético; `migrate:status` confirma `conversation_follows` executada.
- Inspeção funcional/visual em `127.0.0.1:18060` com 46 conversas sintéticas: login local, botão de acompanhar, aviso, estrela e filtro pessoal exibindo um único atendimento. Captura visual móvel observada sem sobreposição. No Chrome desktop, as três páginas da lista foram carregadas; o DOM exibiu 46 IDs únicos, de 1 a 46, em ordem, sem perda de registros. A chegada concorrente foi exercitada por teste de integração.
- Após a publicação da branch do PR, os checks `test` e `validate` concluíram com sucesso no GitHub Actions. `validate` executou regressão completa e testes em MySQL descartável e MariaDB compatível com produção; o job `deploy` foi ignorado.

## Riscos residuais e veredito

**GO técnico para revisão do merge; deploy fora do escopo.** O PR está sem conflitos e os checks remotos passaram, inclusive MySQL/MariaDB. Não houve teste real de provedor, cobrança ou envio, conforme restrição. A revisão humana do diff e a decisão de merge permanecem pendentes.
