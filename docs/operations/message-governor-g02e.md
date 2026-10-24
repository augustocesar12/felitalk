# G0.2-E — menus e saudações contextuais

Implementação local em `codex/message-governor-g02e`, derivada de `ade00a2de81c1672f69c13293a7a6d3118711311` (G0.2-D). O MASTER_PLAN permanece preservado. Não há migration, endpoint, menu estático, APC ou nova máquina de estados. Nenhuma configuração real foi alterada.

## Auditoria anterior à alteração

Dois testes reproduziram a base: quatro inbound consecutivos geravam quatro apresentações do menu; um menu pendente ainda era enviado após a escolha válida do departamento. `department_selection` usa `automation/routing`, sem janela textual padrão. Além disso, a primeira apresentação e a opção inválida diferem no prefixo, escapando de igualdade de texto. `ProcessDomainEvent` serializa efeitos por conversa, mas eventos outbound podem permanecer pendentes enquanto inbound posteriores alteram o contexto. A proteção precisa existir no dispatch e novamente antes do adapter.

`IncomingMessageProcessor` prioriza fluxo interno, seleção de departamento, eventos, vendas e pagamento, retornando antes do auto-reply quando um fluxo trata o inbound. `AutoReplyService` já evita estados de seleção e usa cooldown. `ConversationService` prepara seleção na reabertura inbound em até 24 horas, mas **não prepara seleção na criação de uma nova conversa externa**. Esta é uma lacuna de ciclo de vida anterior à G0.2-E; foi caracterizada por teste e não foi ampliada para uma refatoração de abertura. Para cliente que exija menu no primeiro contato novo, a decisão funcional é pendência P1 antes da ativação desse percurso.

| Produtor existente | Condição / reapresentação | Família contextual | Preservação |
| --- | --- | --- | --- |
| DepartmentSelectionService | awaiting_department_selection; primeira apresentação ou opção inválida | public_departments | Fonte canônica dos departamentos públicos, ordem e nomes configurados. Seleção válida encerra o contexto e mantém a confirmação. |
| InternalServiceFlowService | Menu interno identificado; opção inválida | internal_entry | Mesmo conteúdo dinâmico e identidade interna existentes. |
| InternalServiceFlowService | Escolha de departamento interno ou chamado; opção inválida | internal_departments / ticket_departments | Flags existentes são persistidas antes de criar a intenção, inclusive no caminho síncrono. |
| DepartmentSelectionService / InternalServiceFlowService | Mensagem inicial configurada após escolha válida | department_greeting | Finalidade própria; não é confundida com menu nem confirmação. Novo ciclo/departamento permite novo envio. |
| AutoReplyService | Resposta inicial elegível e cooldown legado/canônico | auto_reply | Flags/cooldown existentes; mudança de contexto torna intenção pendente obsoleta. |
| SalesMenuService | Menu comercial e opção inválida | sales_menu | Status de pedido e confirmação de handoff não são descartados como menus. A navegação explícita existente para status permite reapresentar opções. |
| EventSalesFlowService | Lista de eventos ou evento inválido | event_menu | Estado e disponibilidade dos eventos existentes. |
| EventSalesFlowService | Lista de setores, setor inválido ou pedido de outro setor | sector_menu | Pedido explícito usa inbound de origem; carrinho, reserva, pagamentos e confirmações não entram nesta família. |

## Identidade e políticas

`ContextualMessageIdentity` reconhece somente combinações internas de source/event_type conhecidas, produzidas como bot ou automation. `OutboundIntentService` remove qualquer identidade fornecida pelo caller e captura outra internamente. Integrações não conseguem escolher essa categoria. A intenção armazena família, hashes do contexto/opções e, quando necessário, ID do pedido explícito. Não armazena credenciais nem replica estado das etapas futuras.

O contexto combina tenant, instância, conversa, departamento, status, responsável, último evento de ciclo de vida relevante, flags e etapa **já existentes**, configuração pública relevante e definições disponíveis. Os hashes das opções usam linhas numeradas do produtor; o prefixo de erro não transforma o mesmo menu em outro. Sem opções numeradas, a identidade considera o conteúdo completo. Alteração de disponibilidade, escolha válida, transferência, encerramento, reabertura ou assunção muda/invalida o contexto. O estado esperado da família também é conferido, impedindo que um produtor atrasado carimbe um menu antigo como atual. Não há fuzzy matching.

A identidade contextual participa da `duplicate_suppression` existente, com janela de 120 segundos. Não foi criada política independente. OFF mantém envio normal; SHADOW observa sem suprimir e não cria reserva efetiva para ENFORCE; ENFORCE usa a transação curta e claim atômico da G0.2-B. `context_obsolete` distingue opção pendente incompatível de `duplicate_within_window`. A janela expira e permite recuperação por novo inbound inválido; não há silêncio permanente. Pedido legítimo previsto no menu comercial/setores recebe identidade do inbound de origem: um novo pedido pode repetir o menu e replay do mesmo pedido continua equivalente.

O preflight imediatamente antes do provider revalida também o contexto quando duplicate_suppression está ENFORCE. HP continua independente e prioritária. G0.2-C passa a reter, em falha, os menus contextuais antes não elegíveis à deduplicação. Tentativas incertas continuam reservadas e exigem reconciliação. Retry da mesma intenção não vira nova intenção, e revalidação de contexto continua antes do adapter. A versão corrente passa a `v5-contextual-menus`.

## Validação local

- Reproduções anteriores: 2 falhas esperadas; após a alteração, corrigidas.
- Focados Governor + webhook: 143 aprovados, 2 testes MySQL opt-in ignorados, 791 assertions.
- Regressão completa: 780 aprovados, 2 opt-in ignorados, 4.249 assertions.
- MySQL 8.4.3 descartável em porta 33073, banco novo `felitalk_g02b`: 2 testes multiprocesso aprovados, 53 assertions na execução final. Dois workers **criam** apresentações com prefixos distintos e somente um chama o provider fake; concorrência geral G0.2-B, recuperação, locks e incerteza também passam.
- Medição local da corrida contextual: winner 72,49 ms, loser 41,10 ms; não é estimativa de carga real. Benchmark sequencial G0.2-B: p95 sem colisão 26,424 ms, colisão 8,451 ms, resolução 1,377 ms; não mede volume de produção.
- Lint PHP, Composer validate, build Vite, Pint nos arquivos novos e diff check aprovados. Nenhuma chamada real a Meta/Evolution.

OFF não elimina a mudança de código: intenções reconhecidas passam a capturar identidade, e três flags dos menus internos são gravadas antes da intenção. Essa captura acrescenta consultas; a preparação G0.3 precisa revisar o comportamento OFF, artefato, workers e recuperação de regressões de código.

## Limites e encerramento

Todos os inbound continuam persistidos; a política só avalia outbound. Confirmações configuradas, carrinho, cobranças e outros efeitos indispensáveis não são genericamente removidos. Permissões, licenças ERPRO, consentimento e restrições do provider continuam no caminho canônico. Os índices/schema e as garantias G0.2-A/B/C/D foram reaproveitados.

A janela residual entre a última verificação e a entrada no adapter continua existindo. Futuras famílias de menu precisam de reconhecimento explícito e testes. A lacuna de menu no primeiro contato novo permanece registrada. Não há evidência operacional, homologação integrada, provider real ou ativação. A ausência de staging é decisão operacional do usuário e deverá constar no GO/NO-GO de produção.

Critérios locais para avançar: regressão e focados aprovados, MySQL multiprocesso aprovado, ausência de P0 conhecido nesta implementação, diff íntegro e commit local criado. A G0.3 foi autorizada separadamente e só começa após esse fechamento; G0.4 e APC continuam fora da autorização.
