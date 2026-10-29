# Feedback de seleção inválida e resposta após reabertura

Base: `417a3cee0ec3fbbc9d45771e3a65a0974fe3148d`. Implementação local, sem
publicação ou alteração do piloto SHADOW de produção.

## Diagnósticos reproduzidos

- No teste produtivo das 09:50 de 29/10/2026, o aviso legítimo de opção inválida
  colidiu com a identidade contextual do menu. SHADOW registrou
  `duplicate_within_window`, sem impedir o envio. Os testes também reproduziram
  criação repetida do feedback ao processar novamente a mesma entrada em OFF.
- A página desabilitava o composer na renderização de conversa encerrada.
  O polling atualizava status/mensagens, mas não retornava nem aplicava a
  autorização atual para responder. Era necessário recarregar a página.

## Correção

O DepartmentSelectionService reaproveita o campo existente `menu_request_id`
para feedback por entrada inválida. Ele só cria essa identidade após localizar
um menu inicial enviado com sucesso, no mesmo tenant, canal, conversa, contexto
e opções, anterior à entrada recebida. A chave determinística inclui o menu
daquele ciclo e o inbound persistido. A mesma entrada reutiliza uma única
intenção pelo índice único já existente, inclusive em OFF e sob concorrência.

A identidade do primeiro menu permanece inalterada. Entradas anteriores à
conclusão do envio inicial não ganham uma identidade independente. As proteções
para menu pendente, falhas e delivery_uncertain continuam em vigor. Reprocessar
feedback incerto não solicita novo dispatch nem substitui a intenção original.
Não foram alteradas as políticas ou a identidade dos outros produtores de menu.

O endpoint existente de mensagens recentes passa a retornar `conversation.can_reply`,
calculado pelo ConversationPermissionService após atualizar a conversa e
limitado também pelas permissões da aplicação incorporada. A página aplica o
resultado aos campos e ações, sem apagar rascunhos. Estado aberto isoladamente
não concede acesso. Uma requisição em andamento mantém os botões bloqueados;
se a autorização for revogada durante o envio, seu término não libera os campos.
Uma reabertura que cria outra conversa continua exigindo navegar à conversa nova;
o histórico encerrado não é reaberto artificialmente no frontend.

## Validação

- Regressões PHP: feedback legítimo em OFF/SHADOW/ENFORCE, replay da entrada,
  feedback incerto, menu pendente/obsoleto e primeiro contato.
- MySQL 8.4 descartável, apenas loopback: dois produtores independentes para a
  mesma entrada, provider fake, uma intenção e uma chamada em cada modo.
- API: encerramento, reabertura real por inbound e novo encerramento; usuário
  leitor e outro tenant; permissões read-only e reply em aplicação incorporada.
- JavaScript: reabertura sem reload, preservação de rascunho, envio em andamento,
  dupla submissão, revogação de permissão e sessão incorporada encerrada.

Resultados locais: 869 testes PHP descobertos, 863 aprovados e seis opt-in
MySQL fora da execução SQLite, 4.900 assertions. Três testes da suíte MySQL
atômica executados separadamente: 69 assertions, incluindo dois produtores de
feedback em OFF/SHADOW/ENFORCE, uma intenção e uma chamada ao provider por modo.
Os três outros casos opt-in não foram repetidos nesta correção. JavaScript:
23 testes aprovados. Build, Pint, lint PHP/JavaScript, Composer validate e
git diff --check aprovados. Instância MySQL temporária encerrada após os testes.

Sem migrations, novos endpoints, mudanças em licenciamento, envio para clientes
ou ativação ENFORCE. O teste visual em navegador e o smoke produtivo desta
correção não são substituídos pelos testes automatizados e seguem separados.


## Correção complementar: ações de encerrar e reabrir

O polling atualizava status e compositor, mas os formulários de encerramento e
reabertura eram condicionais ao render inicial. Agora os dois permanecem no DOM,
ocultos e desabilitados quando não permitidos. O endpoint latest existente
retorna can_close e can_reopen pelo ConversationPermissionService; sessões
incorporadas exigem também manage. A atualização altera formulários, menu Mais
ações e data-status-code do badge no mesmo ciclo de sincronização. Usuário leitor,
outro tenant e perda de acesso continuam restritos. Nenhum endpoint ou migration
novo; sem alteração no Governor ou na configuração de encerramento silencioso.

Validação local: 120 testes PHP de ConversationInterfaceTest e
EmbeddedIntegrationTest aprovados (773 assertions), incluindo ciclo
fechada → inbound → aberta → fechada, leitor e outro tenant, grant sem manage
e com manage. Os 25 testes JavaScript foram aprovados, incluindo alternância
das duas ações, permissão ausente,
revogação de acesso e grant encerrado. Build e Pint aprovados. A publicação e
a validação visual em produção desta alteração permanecem separadas.
