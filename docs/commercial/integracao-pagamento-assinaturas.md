# Operação do pagamento de assinaturas

## O que esta integração cobra

Esta integração recebe a mensalidade ou anuidade do FeliTalk via PIX. O Asaas é o provedor recomendado; PagBank permanece disponível para instalações existentes. A conta pertence à plataforma e é administrada somente pelo Super Admin.

Existem dois contextos financeiros diferentes no sistema:

| Contexto | Quem recebe | Onde configurar |
|---|---|---|
| Assinatura do FeliTalk | A conta Asaas ou PagBank da própria plataforma | Super Admin → Planos e faturamento |
| Cobranças feitas pelo cliente aos consumidores dele | A conta do próprio cliente | Configurações financeiras do tenant/departamento |

Tokens, webhooks, pedidos e conciliações não são compartilhados entre esses contextos.

## Termos e hints da tela

| Termo | Significado |
|---|---|
| Ambiente | `sandbox` cria transações de homologação; `production` cria cobranças reais. |
| Processamento | Provedor técnico da conta da plataforma. Asaas é recomendado; o assinante não vê essa escolha. |
| Base URL | Endereço oficial da API correspondente ao provedor e ambiente; URLs arbitrárias são rejeitadas. |
| Token | Credencial da conta que receberá as assinaturas. É criptografada no banco. |
| Segredo do webhook | Valor aleatório com no mínimo 32 caracteres usado para rejeitar notificações não autorizadas. |
| Slug do plano | Identificador técnico estável, como `essential` ou `automation`. |
| Recursos | Chaves funcionais liberadas pelo plano, separadas por vírgula. |
| Limites | Pares `chave:valor`, como `users:15,channels:3`. Ainda servem como parametrização comercial; o bloqueio por consumo requer os medidores. |
| Renovação automática | Gera outra cobrança PIX perto do final da vigência. PIX não é débito automático: o pagador precisa quitar o novo código. |
| Link de pagamento | URL temporária assinada, válida por 10 dias, que mostra valor, vencimento e PIX copia e cola. |

## Configuração inicial no Sandbox

1. Entre em **Super Admin → Planos e faturamento**.
2. Selecione **Sandbox — testes**.
3. Confirme a Base URL de sandbox configurada no sistema.
4. Selecione **Asaas — recomendado** e informe o token de sandbox da conta da plataforma.
5. Gere um segredo aleatório com pelo menos 32 caracteres e salve.
6. Marque **Gateway ativo**.
7. Cadastre ou revise os planos. Quatro planos iniciais já são criados pela migração.
8. Vincule uma empresa a um plano. A empresa precisa ter e-mail financeiro, telefone celular e CPF/CNPJ válidos.
9. Clique em **Gerar cobrança**.
10. Abra o link de pagamento e valide o código PIX.
11. Clique em **Ativar confirmação automática no Asaas**.
12. Faça a simulação no Sandbox e confirme que a fatura passa para `paid` e a assinatura para `active`.

Somente depois desse roteiro deve-se trocar ambiente, Base URL e token para produção. Nunca reutilize token ou pedido de sandbox em produção.

## Emissão da cobrança

Ao clicar em **Gerar cobrança**, o sistema:

1. trava a assinatura durante a criação para evitar concorrência;
2. calcula o período mensal ou anual;
3. cria número e referência únicos;
4. localiza ou cria o cliente no Asaas e envia o pagamento com uma referência externa única (ou usa `/orders` e idempotência no PagBank legado);
5. recebe e armazena o PIX copia e cola;
6. disponibiliza um link temporário assinado;
7. registra a ação na auditoria da plataforma.

Se o operador clicar novamente para o mesmo período, a fatura e o PIX existentes são reutilizados. Se uma tentativa falhar, ela pode ser reprocessada com uma nova referência sem criar duas faturas para o mesmo período.

## Confirmação e conciliação

No Asaas, o Super Admin cadastra automaticamente `POST /webhooks/platform-billing/asaas`; o segredo é validado pelo cabeçalho `asaas-access-token`. O endpoint PagBank legado continua em `POST /webhooks/platform-billing/pagbank`. Ambos rejeitam segredo ausente ou incorreto.

Estados tratados:

| Evento PagBank | Fatura | Assinatura |
|---|---|---|
| `PAID` | `paid`, com data de pagamento | `active`, vigência atualizada |
| `DECLINED` | `declined` | sem ativação |
| `CANCELED` | `canceled` | sem ativação |
| `EXPIRED` | `expired` | sem ativação |
| `REFUNDED` | `refunded` | `past_due`, com 7 dias de carência |

No Asaas, `PAYMENT_RECEIVED` ativa a assinatura. `PAYMENT_OVERDUE`, exclusão, estorno e reprovação de risco são conciliados. `PAYMENT_CONFIRMED` não libera acesso definitivamente, evitando ativação antes do efetivo recebimento.

Notificações repetidas são idempotentes. Um segundo webhook `PAID` não altera novamente a data de pagamento nem amplia o período contratado.

## Renovação e inadimplência

O comando `php artisan billing:renew` roda diariamente às 06:00 pelo scheduler:

- expira cobranças pendentes que passaram do vencimento;
- muda assinatura vencida de `active` para `past_due`;
- registra sete dias de carência;
- muda para `suspended` quando a carência termina;
- emite a próxima cobrança até cinco dias antes do fim do período quando a renovação automática estiver ativa.

Para que isso opere em produção, o servidor precisa executar continuamente o scheduler do Laravel. Suspensão financeira é registrada, mas esta entrega não interrompe automaticamente o recebimento de mensagens nem apaga dados.

## Segurança e dados sensíveis

- token e segredo são criptografados pelo Laravel antes de chegar ao banco;
- campos secretos não são renderizados novamente no HTML;
- o link de pagamento possui assinatura e expiração;
- cada fatura usa uma referência externa única; no PagBank ela também é enviada como chave explícita de idempotência;
- não se armazena a resposta completa do provedor, somente identificadores e dados mínimos de diagnóstico;
- falhas de emissão geram alerta da plataforma;
- alterações do gateway, plano, assinatura e emissão entram em `platform_audit_logs`.

O segredo do webhook deve ser tratado como credencial. Não o inclua em chamados, screenshots ou logs compartilhados. Ao suspeitar de exposição, gere outro segredo no Super Admin e recadastre a confirmação automática.

## O que ainda não está incluído

- emissão e cancelamento de NFS-e;
- cobrança recorrente automática em cartão;
- boleto;
- estorno iniciado pelo Super Admin (o webhook reconhece estorno feito no PagBank);
- prorrata automática na troca de plano;
- cupons, descontos, tributos e itens adicionais;
- cobrança automática de excedentes de usuários, canais, IA ou automações;
- envio automático do link por e-mail ou WhatsApp.

Esses itens devem ser definidos com a política comercial e fiscal antes da próxima fase. A integração entregue já permite cobrar, receber, conciliar e ativar assinaturas via PIX usando Asaas ou PagBank.

## Checklist para produção

- [ ] Razão social, CPF/CNPJ e e-mail financeiro das empresas revisados.
- [ ] Conta Asaas da plataforma verificada e apta a receber PIX (ou PagBank legado).
- [ ] Emissão e webhook homologados no Sandbox.
- [ ] HTTPS público e certificado válidos na aplicação.
- [ ] `APP_URL` público correto, pois ele compõe a URL do webhook.
- [ ] Token e Base URL trocados juntos para produção.
- [ ] Segredo forte e exclusivo configurado.
- [ ] Scheduler em execução e monitorado.
- [ ] Alertas e auditoria revisados.
- [ ] Termos de cobrança, cancelamento, carência e retenção publicados.
- [ ] Processo fiscal de NFS-e definido fora ou dentro do produto.
