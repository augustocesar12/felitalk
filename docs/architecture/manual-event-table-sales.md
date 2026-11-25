# Venda manual de mesas — preparação local (25/11/2026)

## Escopo

Implementação originada no worktree isolado `C:\laragon\www\etec-pro-manual-sales` e aplicada à revisão atual da `main` para publicação. A integração Pagar.me P1.1 está em outro worktree e não foi misturada. A validação local não executou cobrança, estorno ou mensagem real.

O gestor marca, no cadastro do atendente e **por departamento**, quem pode acessar **Vendas de mesas**. O novo campo `department_user.can_manual_sell_event_tables` começa falso; atendente sem autorização não acessa a página nem registra venda, mesmo conhecendo a URL. Administradores globais continuam autorizados. A permissão do usuário, a habilitação de vendas do departamento, o evento e a organização são conferidos no servidor.

## Operação

Em **Vendas de mesas**, o atendente escolhe o evento e a mesa disponível, informa comprador, telefone opcional, forma de recebimento (`dinheiro`, `Pix recebido fora do sistema` ou `maquininha`), referência obrigatória para Pix/maquininha e confirma que conferiu o pagamento. O preço vem da mesa no banco, em centavos; valor enviado pelo navegador é ignorado. A venda só entra durante a janela comercial do evento. Mesas inativas, bloqueadas, vendidas ou reservadas em carrinho ativo não podem ser vendidas manualmente. A transação usa lock pessimista na mesa e unicidade da venda e da referência de pagamento para impedir registros duplicados.

A venda manual fica em `event_manual_sales`, vinculada a organização, evento, departamento, mesa e usuário vendedor. `event_tables.manual_sale_id` identifica a venda atual. A alocação guiada ignora essas mesas; a confirmação de pagamento de um carrinho também rejeita uma mesa vendida manualmente. O painel de gestão de eventos inclui as vendas manuais no total e mostra comprador e vendedor. O fluxo não cria `ConversationPayment` artificial, não aciona gateway e não envia WhatsApp.

O histórico `event_table_activities` guarda quem criou ou editou mesa, reservou ou liberou no fluxo guiado e confirmou venda manual ou por gateway, com estado anterior e posterior. Quando a ação é automática, `user_id` pode ficar nulo. O painel mostra as últimas ações; o banco conserva todas. O registro de venda manual não possui edição, exclusão ou estorno automático. Correção de venda com dinheiro recebido exige procedimento financeiro antes de liberar uma mesa; esse fluxo não foi autorizado nesta etapa.

## Arquivos

- Migration `database/migrations/2026_11_25_000001_create_manual_event_table_sales.php`: permissão, vendas, FK da mesa e histórico.
- Models `EventManualSale`, `EventTableActivity` e relação em `EventTable`.
- Serviço `ManualEventTableSaleService`: validação e transação.
- Controller `EventManualSaleController`, rotas `events.sales.*`, telas `resources/views/events/sales/*` e link no menu lateral.
- Administração: `AttendantSettingsController`, formulário de atendente e método de permissão em `User`.
- Integração de disponibilidade e trilha: `EventTableAllocator`, `EventCartService`, `EventPaymentLifecycleService` e `EventController`.
- Testes `ManualEventTableSalesTest`.

## Verificação e limitações

Baseline do módulo de eventos antes da mudança: **25 testes, 129 assertions**. Após a implementação, venda manual e regressão de eventos passaram em SQLite descartável: **34 testes, 175 assertions**. A suíte dirigida da venda manual passou no **MySQL Community 8.4.3 descartável**: **9 testes, 46 assertions**, incluindo reversão e reaplicação da migration. O servidor MySQL de teste foi desligado após a validação; nenhum banco operacional foi acessado. A interface foi renderizada por teste HTTP; não houve inspeção visual em navegador isolado nem mensagem real.

Antes de disponibilizar para uso, revisar regras comerciais: meios aceitos fora do sistema, exigência de comprovante, política para erro de lançamento, devolução e conciliação de caixa. O registro manual depende da confirmação humana de recebimento; ele não prova pagamento por consulta externa. Sem política aprovada, uma venda manual confirmada não pode ser cancelada pela interface. Quando a integração Pagar.me for incorporada, aplicar as duas frentes no mesmo release testado e repetir os testes de coexistência e concorrência.

## Rollback

Enquanto não houver dados, a migration pode ser revertida em banco descartável após retirar as rotas da página. Com vendas registradas, não remover a migration nem apagar `event_manual_sales` ou `event_table_activities`; retirar o acesso pela permissão por departamento e preservar os registros financeiros e a trilha. O rollback da release troca somente o código; a migration permanece aplicada.
