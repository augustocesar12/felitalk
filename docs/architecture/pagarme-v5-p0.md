# ETEC — Pagar.me V5 P0 (24/11/2026)

## Escopo e veredito

**GO para P1 de implementação controlada; NO-GO para ativação ou homologação operacional.** Esta P0 valida payloads e extração de respostas **sintéticas**, sem chamada à API, sem sandbox autorizado, credenciais, banco, mensagens, commit ou deploy. As diferenças de conta e o vínculo entre pedido de checkout e link ainda exigem prova no ambiente de teste da conta contratada.

## Inventário da operação atual

| Componente | Evidência | P1 |
| --- | --- | --- |
| Atendimento guiado, escolha, quantidade, carrinho e total | `PaymentFlowService` (`startFlow`, `handleIncomingMessage`, `createChargeAndSendPix`, `cartTotal`); `DepartmentPaymentProduct`; `EventCartService` | Reaproveitar entrada, carrinho e cálculo no servidor; incluir escolha de método antes da criação. |
| Venda e pagamento | `ConversationPayment`, `items_snapshot`, `payer_snapshot`, `EventCart`, `EventPaymentLifecycleService` | Reaproveitar ciclo de venda; persistir `link_id`, `order_id`, `charge_id` e tentativa em entidade/colunas próprias com índices únicos por organização e provedor. |
| PagBank | `PagBankService`, `PagBankWebhookController`, `/webhooks/pagbank` | Preservar sem mudança funcional. Adicionar adaptador Pagar.me em ramo próprio. |
| Configuração e credenciais | `Department.payment_provider`, `payment_settings`, `payment_credentials` com cast `encrypted:array`; `DepartmentSettingsController` aceita somente três provedores | Adicionar flag desligada, credenciais Pagar.me por departamento/organização, teste de conexão e seleção por **método**. Não misturar credenciais de provedores. |
| Pix e QR | `sendPixMessages`, `storeProviderQrCode`, `OutboundIntentService` | Reaproveitar envio de texto, código e anexo. Baixar URL do QR apenas com HTTPS e host Pagar.me esperado, limite de tamanho/tempo e sem redirecionamento externo; ou gerar PNG local do código Pix. |
| Link na conversa | `sendPixMessages` já envia `payment_url` quando presente | Reaproveitar o envio de link com texto específico para cartão. |
| Webhooks, confirmação, Governor | `PagBankWebhookController`, `markPaymentAsPaid`, `EventPaymentLifecycleService` com lock; `OutboundIntentService` | Criar endpoint Pagar.me separado; só confirmar após consulta autenticada. Manter `OutboundIntent`/Governor para notificações. |
| Testes | `PaymentFlowTest`, `PagBankWebhookTest`, `DepartmentPaymentSettingsTest`, `EventTableSalesTest`, testes do Governor | Acrescentar testes de integração com `Http::fake` em P1, sem alterar expectativas PagBank. |

O fluxo atual usa **um** `payment_provider` por departamento, apesar de `paymentMethodEnabled` prever Pix e cartão. A seleção independente de gateway por método exige um mapa novo com fallback para a configuração legada. `PaymentFlowService` hoje cria no provedor antes de gravar `ConversationPayment` e `createChargeAndSendPixWithRecovery` pode repetir a chamada após erro: P1 deve reservar a tentativa e consultar antes de qualquer repetição após timeout. `conversation_payments` tem unicidade `(provider, provider_payment_id)`, mas não em `external_reference`; isso não basta para impedir links/pedidos duplicados.

## POC de contrato

`PagarMeV5Poc` monta requisições sem I/O e extrai respostas sintéticas. `PagarMeV5PocTest` cobre centavos inteiros, itens, validade, parcelamento, um pagamento aprovado e referências. A coleção [`pagarme-v5-p0.postman_collection.json`](../postman/pagarme-v5-p0.postman_collection.json) aponta deliberadamente para domínio `.invalid` e não contém autenticação. Não é evidência de aceite da API.

**Pix** — `POST /orders`: `code=org1-sale42`, `items=[{description:"Servico sintetico",amount:2500,quantity:2}]`, `customer` com nome, email, documento e telefone, `payments=[{payment_method:"pix",pix:{expires_in:1800}}]`. Resposta sintética reduzida:

```json
{"id":"or_mock_42","code":"org1-sale42","status":"pending","charges":[{"id":"ch_mock_42","status":"pending","last_transaction":{"id":"tran_mock_42","qr_code":"PIX-SINTETICO","qr_code_url":"https://example.test/qr.png","expires_at":"2026-11-24T15:00:00Z"}}]}
```

O identificador de pedido é `id` (`or_`), o de cobrança é `charges[].id` (`ch_`); `charges[].last_transaction.qr_code`, `qr_code_url` e `expires_at` alimentam código, imagem e prazo. A referência da venda vai em `code`, limite documentado de 52 caracteres. O exemplo oficial exige nome, email, documento e telefone; para contas PSP o cadastro completo pode exigir endereço. A resposta real pode variar por configuração de conta.

**Cartão** — `POST /paymentlinks`: `type=order`, `order_code=org1-sale42`, `accepted_payment_methods=["credit_card"]`, `operation_type=auth_and_capture`, `max_paid_sessions=1`, `expires_in=60`, `cart_settings.items=[{name:"Servico sintetico",amount:2500,default_quantity:2}]`, `installments=[{number:1,total:5000},{number:2,total:5000}]`. Resposta sintética reduzida:

```json
{"id":"pl_mock_42","url":"https://example.test/checkout","status":"active","max_paid_sessions":1}
```

`max_paid_sessions=1` limita sessões **pagas**; não impede várias sessões/pedidos pendentes. P1 deve guardar `pl_` e `order_code` na tentativa local; a resposta de exemplo oficial do link não devolve `order_code`, então não se pode exigir esse eco. Quando surgir `order.paid` ou `charge.paid`, localizar o pedido pelo `code/order_code` e consultar pedido/cobrança autenticados, verificando também o vínculo ao `pl_` no payload real. **A presença e o caminho desse vínculo em webhook/GET não foram comprovados nesta P0**: é bloqueador de homologação do cartão. Nunca confirmar pelo status do link isoladamente.

## Compatibilidade

| Capacidade | PagBank atual | Pagar.me V5 P0 |
| --- | --- | --- |
| Pix e QR na conversa | Implementado | Payload e extração mockados; envio reaproveitável em P1 |
| Cartão | `PagBankService` tem cobrança própria; fluxo guiado atual termina em Pix | Link hospedado mockado; sem dados de cartão no ETEC |
| Identificador | `reference_id`, pedido e cobrança | `code/order_code`, `or_`, `ch_`, `pl_` |
| Prazo | Configurado no serviço PagBank | `pix.expires_in` em segundos; link `expires_in` em minutos |
| Confirmação | Webhook PagBank e lifecycle existente | Eventos `order.paid`, `charge.paid`; consulta autenticada obrigatória em P1 |
| Gateway por método | Provider único no departamento | Exige mapa Pix/cartão com fallback legado |

## Proposta P1 e reconciliação

1. Criar flag Pagar.me desligada por padrão e configuração de gateway Pix/cartão por departamento, validada dentro da organização. Preservar `payment_provider` como fallback. Nunca mostrar chave `sk_*` ao browser; usar `payment_credentials` cifrado.
2. Criar interface pequena para `createPixPayment`, `createCreditCardPaymentLink`, `getPaymentStatus`, `processWebhook` e `cancelPayment` quando suportado; adaptar somente borda de seleção/normalização, sem reescrever PagBank.
3. Antes do POST, persistir tentativa com referência única, itens e total em centavos, método, provedor, estado `creating` e chave local única. Serializar por venda/carrinho. Após timeout, marcar `unknown`, buscar por referência/ID e **não** recriar automaticamente. Verificar se a API oferece chave de idempotência para estes endpoints; não presumir suporte.
4. Para Pix, guardar `or_`, `ch_`, `tran_`, expiração e código. Para cartão, guardar `pl_` e, após checkout, `or_`/`ch_` verificados; rejeitar IDs vinculados a outra organização, tentativa, valor, moeda, método ou referência. `max_paid_sessions=1` é defesa adicional.
5. Endpoint de webhook específico, com isolamento por conta/departamento. Não confiar no evento como prova de pagamento: buscar pedido e cobrança com a chave da organização, conferir `paid`, `paid_amount`, `BRL`, método e referência. Registrar `hook_` único, aceitar duplicatas e eventos fora de ordem sem retroceder `paid`. Só então usar `markPaymentAsPaid` e os envios via `OutboundIntent`/Governor. Não registrar payload bruto com PII/cartão em logs.
6. Job periódico consulta tentativas `pending/unknown` por ID. Expiração local bloqueia nova venda automática, mas pagamento tardio verificado precisa de tratamento operacional, especialmente mesas reservadas. Reconciliação deve registrar divergências, não marcar `paid` sem correspondência completa. Testes P1: timeouts, duplicados, fora de ordem, dois tenants, troca de método, valores divergentes, QR inválido, checkout com múltiplos pedidos e regressão PagBank.

## Bloqueadores e fontes

- **Comercial:** conta Pagar.me V5 e Pix/checkout cartão habilitados, regras de parcelamento/juros e prazo, quem é o recebedor por organização, políticas de cancelamento/estorno e acesso a ambiente de teste autorizado.
- **Técnico:** confirmar formato real de `order_code` no pedido de checkout/webhook, relação `pl_→or_→ch_`, payloads de eventos, método de autenticação/origem do webhook e consulta por referência, sem depender de suposições. Resolver a criação antes da persistência e retry automático; não usar a lógica atual para Pagar.me sem isso.

Fontes oficiais consultadas: [Pix](https://docs.pagar.me/reference/pix-2), [criar pedido](https://docs.pagar.me/reference/criar-pedido-2), [criar link](https://docs.pagar.me/reference/criar-link), [checkout link](https://docs.pagar.me/reference/checkout-link), [eventos de webhook](https://docs.pagar.me/reference/eventos-de-webhook-1), [obter link](https://docs.pagar.me/reference/obter-link).
