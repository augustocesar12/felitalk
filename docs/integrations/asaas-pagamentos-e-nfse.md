# Asaas: pagamentos e preparação de NFS-e

## Objetivo

O pagador não escolhe nem precisa conhecer o fornecedor técnico. A interface apresenta somente as formas aceitas: PIX, cartão e boleto. Internamente, o departamento usa um adaptador financeiro; o padrão para novos cadastros é o Asaas.

Quando duas ou mais formas estão habilitadas, o sistema cria a cobrança Asaas com `billingType=UNDEFINED`. O pagador escolhe a forma no checkout hospedado. Isso evita que número do cartão e CVV passem pelo FeliTalk. Quando apenas PIX está habilitado, o sistema também consulta o QR Code e envia o copia e cola na conversa.

Referências oficiais:

- https://docs.asaas.com/reference/create-new-payment
- https://docs.asaas.com/reference/create-new-webhook
- https://docs.asaas.com/docs/create-new-webhook-via-api
- https://docs.asaas.com/reference/schedule-invoice

## Configuração por cliente

Em **Configurações → Departamentos → Editar → Processamento do pagamento**:

1. habilite cobranças;
2. escolha **Automático — recomendado**;
3. salve o departamento e abra **Configurar/testar**;
4. selecione Sandbox;
5. informe a credencial da conta de recebimento;
6. informe um segredo de confirmação com 32 a 255 caracteres;
7. habilite PIX, cartão e/ou boleto;
8. salve e teste a comunicação;
9. clique em **Ativar confirmação automática**;
10. execute uma venda de homologação e confirme a baixa.

As credenciais são armazenadas em `payment_credentials` com cast `encrypted:array`. Configurações não sensíveis continuam em `payment_settings`. A migração move tokens antigos de PagBank e AbacatePay para o campo criptografado.

## Webhook e conciliação

O sistema cadastra automaticamente `POST {APP_URL}/webhooks/asaas` na conta e envia um `authToken`. O receptor compara esse valor com o cabeçalho `asaas-access-token`, coloca o evento em um job criptografado na fila `payments` e responde HTTP 202 imediatamente.

Eventos tratados:

| Evento | Ação local |
|---|---|
| `PAYMENT_RECEIVED` | baixa definitiva, recibo e eventual agendamento de NFS-e |
| `PAYMENT_CONFIRMED` | aguarda; não libera definitivamente |
| `PAYMENT_OVERDUE` | pagamento expirado |
| `PAYMENT_DELETED` | cancelado |
| `PAYMENT_REFUNDED` / `PAYMENT_REFUND_IN_PROGRESS` | reembolsado |
| `PAYMENT_REPROVED_BY_RISK_ANALYSIS` | falhou |

O Asaas entrega webhooks no modelo “pelo menos uma vez”. A baixa local já é idempotente: repetir `PAYMENT_RECEIVED` não duplica os efeitos.

## NFS-e

A estrutura de documentos fiscais e o agendamento Asaas estão implementados, mas ficam desativados por padrão. Para ativar, informe código municipal, nome e descrição do serviço e valide previamente no Sandbox com a contabilidade.

Ao receber `PAYMENT_RECEIVED`, o sistema agenda uma nota vinculada ao pagamento e salva o acompanhamento em `fiscal_documents`. Uma referência única impede agendamento duplicado.

Importante: disponibilidade, autenticação, códigos de serviço, retenções e alíquotas variam por município. Antes da produção, configure os dados fiscais da conta Asaas e revise o objeto de tributos com o contador. A integração não deve decidir enquadramento fiscal automaticamente.

## Limitações conscientes

- parcelamento e juros seguem as regras habilitadas na conta/checkout;
- cartões são processados no checkout hospedado, não digitados no FeliTalk;
- a tela ainda mantém integrações legadas para clientes existentes;
- NFS-e automática exige homologação municipal individual;
- split e subcontas Asaas não foram ativados nesta fase.
