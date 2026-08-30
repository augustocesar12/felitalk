# Venda de mesas para eventos

## Arquitetura reutilizada

O módulo usa o mesmo fluxo financeiro já existente no sistema:

1. o departamento precisa ter `payment_enabled`, um `payment_provider`, PIX habilitado e provider validado;
2. o checkout cria um `ConversationPayment` com `source = event_table_sale` e `event_cart_id`;
3. `PaymentFlowService` recalcula os itens do carrinho no servidor e chama `AbacatePayService` ou `PagBankService`;
4. os endpoints existentes `/webhooks/abacatepay` e `/webhooks/pagbank` continuam recebendo a confirmação;
5. `EventPaymentLifecycleService` converte locks em venda dentro da mesma transação que confirma o pagamento;
6. o comprovante PDF existente recebe evento, data, local, setores e números das mesas.

Não existem credenciais, gateway, implementação de PIX ou webhook exclusivos do módulo de eventos.

## Feature flag e autorização

O recurso é habilitado por `departments.event_table_sales_enabled`. A disponibilidade exige também:

- organização correta;
- vínculo ativo do usuário com o departamento para operação no atendimento;
- papel administrativo, gestor ou responsável para administração;
- departamento autorizado no evento, ou evento configurado para todos os departamentos habilitados;
- evento ativo e dentro da janela de vendas.

As regras são verificadas no backend por `EventAuthorizationService` e nos serviços de domínio. Ocultar botões e menus é apenas uma consequência visual dessas regras.

## Dados e estados

- `events`: evento, janela de vendas e estratégia de alocação;
- `event_department`: departamentos explicitamente autorizados;
- `event_sectors`: preço e capacidade por setor;
- `event_tables`: numeração, sequência, posição visual, bloqueio administrativo e venda confirmada;
- `event_carts` e `event_cart_items`: carrinho multissetor;
- `event_cart_item_table`: mesas de cada item;
- `event_table_locks`: histórico dos locks e liberações;
- `conversation_payments`: pedido/cobrança existente, agora com origem e vínculo opcional ao carrinho.

O status exibido de uma mesa é derivado de venda confirmada, bloqueio administrativo e lock válido. O campo de status da mesa não é usado como fonte única da verdade.

## Concorrência e alocação

`EventTableAllocator` abre uma transação, bloqueia pessimisticamente as linhas das mesas do setor com `lockForUpdate`, libera locks vencidos, recalcula a disponibilidade e só então cria item e locks.

A estratégia padrão `contiguous_preferred` procura o primeiro bloco consecutivo suficiente, sempre pela menor sequência. Quando não houver bloco, usa as menores mesas disponíveis apenas se o evento permitir divisão. Isso reaproveita lacunas liberadas e evita depender de um contador de última mesa.

## Expiração e idempotência

O carrinho recebe `expires_at` absoluto ao ser criado. Adicionar itens não renova esse prazo. Durante o pagamento, o vencimento acompanha a cobrança gerada pelo provider.

Execute o scheduler do Laravel em produção. O comando agendado é:

```bash
php artisan events:expire-carts
```

Ele roda a cada minuto, marca cobranças/carrinhos vencidos e libera locks. Consultas de alocação também liberam locks vencidos de forma lazy.

O carrinho possui no máximo uma cobrança, a referência externa do evento é determinística e o PagBank recebe uma chave de idempotência determinística. Webhooks repetidos não repetem venda, comprovante ou mensagem. Uma aprovação recebida depois que o carrinho expirou ou foi cancelado é registrada para auditoria, mas não revende mesas já liberadas.

## Operação

1. habilite pagamento PIX e venda de mesas no departamento;
2. valide a conexão com o provider já configurado;
3. acesse **Eventos e mesas**, crie o evento e seus setores;
4. gere a faixa de mesas e ajuste o mapa, se necessário;
5. no atendimento, use **Venda de evento** ou deixe o fluxo automático apresentar os eventos disponíveis;
6. acompanhe carrinhos, locks, pagamentos e vendas pelo painel do evento.

Para publicar, rode as migrations e mantenha o scheduler ativo:

```bash
php artisan migrate --force
php artisan schedule:run
```
