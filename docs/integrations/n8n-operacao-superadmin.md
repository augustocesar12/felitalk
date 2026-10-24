# Operação da integração n8n pelo Super Admin

## Objetivo e escopo

### Compatibilidade do release Message Governor G0.3

O contrato de `POST /api/v1/integrations/commands` para `message.send` permanece
`type`, `conversation_id`, `body` e cabeçalho `Idempotency-Key`. A aplicação fixa
`integration/conversation/normal`. Os campos `priority`, `source`, `purpose`,
`human_precedence_exempt`, `deduplication_exempt` e `cooldown_key`, quando enviados
com valor, passam a causar HTTP 422. Remova esses campos do nó HTTP do workflow;
não substitua essa correção por retry com outra chave. Essa validação é do
contrato e continua ativa mesmo com todas as políticas do Governor em OFF.

HTTP 202 confirma persistência do comando, não entrega WhatsApp. Com precedência
humana ENFORCE, a intenção pode terminar `suppressed`; consulte a mensagem pelo
endpoint existente e respeite esse resultado. Não recrie o mesmo texto com nova
Idempotency-Key para contornar uma supressão. Erros 409 indicam reutilização da
chave para outro conteúdo; timeout deve consultar o resultado antes de reenviar.

Os arquivos versionados contêm documentação, mas não uma exportação dos workflows
ativos. A compatibilidade dos nós em execução ainda precisa ser conferida pelo
operador antes da publicação. A G0.3 não consultou nem modificou o n8n real. A
inscrição em `message.sent` ou `*` exige filtro de origem/tipo e deduplicação de
`event_id`; a prevenção completa de ciclos continua sendo validação operacional.

Este guia descreve a configuração, homologação, ativação, monitoramento, rollback e manutenção da integração entre o FeliTalk e o n8n. As configurações são isoladas por empresa: webhooks, motor de automação, Client ID, Secret e permissões de um cliente não devem ser reutilizados por outro.

A integração tem dois sentidos:

1. **FeliTalk → n8n:** eventos são entregues por webhook HTTPS assinado com HMAC.
2. **n8n → FeliTalk:** o workflow usa a API de integrações para consultar conversas, enviar mensagens ou criar oportunidades.

## Termos usados na tela

| Termo | Significado |
|---|---|
| Host autorizado | Domínio que tem permissão para receber eventos. A lista impede envio para destinos arbitrários. |
| Motor interno | As regras automáticas continuam sendo executadas no FeliTalk. |
| Motor externo / n8n | O n8n assume o processamento de novas mensagens recebidas. |
| Receptor | URL HTTPS de um Webhook de produção do n8n. |
| Evento | A ocorrência que dispara o workflow, como `message.received`. |
| Segredo HMAC | Segredo compartilhado que assina e autentica o corpo do webhook. |
| Client ID e Secret | Credenciais usadas pelo n8n para chamar a API do FeliTalk. |
| Idempotency-Key | Chave única de um comando, usada para impedir efeitos duplicados. |

O segredo HMAC e o Secret da API têm finalidades diferentes e não devem ser iguais.

## Pré-requisitos

- n8n publicado em HTTPS com certificado válido;
- URL de produção do Webhook criada no n8n;
- worker Laravel executando as filas `events` e `automations`;
- scheduler Laravel executando `messaging:dispatch` a cada minuto;
- módulo `automation_advanced` disponível para o cliente;
- canal WhatsApp ativo para testes de resposta;
- acesso de Super Admin ao FeliTalk;
- mecanismo persistente de deduplicação de `event_id` no workflow.

Em produção, executar workers supervisionados:

```text
php artisan queue:work rabbitmq --queue=events --timeout=120 --tries=1
php artisan queue:work rabbitmq --queue=automations --timeout=120 --tries=1
```

## 1. Autorizar o domínio do n8n

Acesse **Super Admin → Automações**. Em **Hosts n8n autorizados**, informe um domínio por linha.

Correto:

```text
n8n.empresa.com
automacoes.parceiro.com
```

Incorreto:

```text
https://n8n.empresa.com
n8n.empresa.com/webhook/teste
*.empresa.com
```

Somente HTTPS é aceito. A lista da tela é combinada com `AUTOMATION_WEBHOOK_HOSTS`, quando essa variável estiver definida no ambiente. Um host usado por cliente com motor externo não pode ser removido até o cliente voltar ao motor interno ou usar outro host autorizado.

## 2. Habilitar automações para o cliente

Acesse **Super Admin → Empresas → cliente → Fluxo n8n deste cliente**.

- Sem licença ERPro: o Super Admin pode marcar **Disponibilizar automações avançadas para este cliente**. Isso libera somente `automation_advanced`; não transforma o plano Essencial em Pro.
- Com licença ERPro: o módulo é controlado pela licença e não pode ser sobrescrito localmente.

Na primeira configuração, mantenha o motor **Interno**. Assim, o webhook pode ser testado sem retirar as regras locais de operação.

## 3. Cadastrar o receptor

Use **Novo receptor** e preencha:

- **Evento:** comece com `message.received`;
- **URL HTTPS:** URL de produção completa do Webhook n8n;
- **Segredo HMAC:** valor aleatório com pelo menos 32 caracteres;
- **Ativar agora:** permite que novos eventos sejam entregues.

Eventos disponíveis:

| Evento | Quando ocorre |
|---|---|
| `message.received` | Nova mensagem recebida do cliente. É o evento principal para automação de atendimento. |
| `message.sent` | Mensagem enviada com sucesso pelo provedor. |
| `message.failed` | Falha registrada no envio de mensagem. |
| `message.status_changed` | Mudança de estado, como envio, entrega ou leitura. |
| `opportunity.created` | Nova oportunidade criada no CRM pela integração. |
| `*` | Todos os eventos externos publicados. Use somente se o workflow tratar cada tipo explicitamente. |

O segredo é criptografado com `APP_KEY`. Alterar o segredo no formulário substitui o anterior; deixar o campo vazio mantém o valor atual.

Cada receptor também possui:

- **Nome:** identificação humana do workflow;
- **Ambiente:** homologação ou produção;
- **Publicação:** rascunho, em homologação ou publicado;
- **Versão:** versão funcional ou data da implantação.

Eventos reais são entregues somente a receptores ativos com ambiente **Produção** e publicação **Publicado**. Um receptor novo nasce como rascunho de homologação. Para publicar, primeiro execute um teste bem-sucedido. Alterar URL ou segredo invalida o teste anterior e exige nova homologação.

## 3.1 Parâmetros operacionais por cliente

| Parâmetro | Efeito |
|---|---|
| Timeout HTTP | Tempo máximo de espera por resposta do n8n, entre 5 e 60 segundos. |
| Falhas para contingência | Quantidade de falhas finais consecutivas antes de criar alerta e executar fallback. |
| Ação de contingência | Voltar ao motor interno, desativar o receptor, enviar a conversa à fila humana ou somente alertar. |
| Modo de operação | Informa ao workflow se o atendimento é assistido ou automático. |
| Departamento padrão | Contexto de roteamento enviado ao n8n. |
| Transferência após interações | Limite de contexto enviado para o workflow decidir a transferência humana. |

Os campos de modo, departamento e limite de interações são enviados no bloco `automation` do evento. A decisão de transferência deve ser implementada no workflow; timeout, contagem de falhas e fallback são aplicados pelo FeliTalk.

## 4. Validar o webhook no n8n

Cada entrega contém:

```json
{
  "schema_version": 1,
  "event_id": "0f31f8ca-0000-4000-8000-123456789abc",
  "type": "message.received",
  "organization_id": 2,
  "conversation_id": 123,
  "occurred_at": "2026-09-06T20:30:00Z",
  "data": {
    "id": 456,
    "body": "Mensagem do cliente",
    "message_type": "text",
    "direction": "inbound",
    "status": "received",
    "contact_phone": "5511999999999"
  }
}
```

Cabeçalhos:

- `X-FeliTalk-Event-Id` — mesmo identificador de `event_id`;
- `X-FeliTalk-Timestamp` — instante usado na assinatura;
- `X-FeliTalk-Signature` — HMAC SHA-256 em hexadecimal.

Validação obrigatória no workflow:

```text
assinatura_esperada = HMAC_SHA256(segredo, timestamp + "." + corpo_http_original)
```

Regras:

- comparar assinaturas em tempo constante;
- tolerar no máximo cinco minutos de diferença no timestamp;
- usar o corpo HTTP bruto, sem reserializar JSON;
- rejeitar assinatura ausente ou inválida;
- deduplicar `event_id` persistentemente;
- responder 2xx somente depois de aceitar o evento de modo durável.

O FeliTalk tenta entregar novamente em falhas HTTP ou de conexão. São até seis tentativas, com espera crescente. Entregas podem chegar fora de ordem; use `occurred_at` e consulte o estado atual antes de tomar decisões irreversíveis.

## 5. Criar credenciais da API

Em **Credenciais do n8n para a API**, informe:

- **Nome:** identificação operacional, por exemplo `n8n - atendimento principal`;
- **Origem:** somente esquema e host, por exemplo `https://n8n.empresa.com`;
- **Permissões:** somente as necessárias.

| Permissão | Autoriza |
|---|---|
| `read` | Consultar conversa e mensagens. |
| `messages:send` | Enfileirar resposta para o WhatsApp. |
| `crm:write` | Criar oportunidade no CRM. |

Após criar, o Secret aparece uma única vez. Guarde-o nas credenciais protegidas do n8n. O banco mantém somente SHA-256 do Secret, portanto não há recuperação; em caso de perda, faça rotação.

Headers da API:

```text
X-Client-Id: CLIENT_ID_DO_CLIENTE
Authorization: Bearer SECRET_DO_CLIENTE
```

A empresa é derivada da credencial. O workflow nunca deve enviar nem escolher livremente um `organization_id` para trocar de cliente.

## 6. API para o n8n

Base: `APP_URL/api/v1/integrations`.

| Método e rota | Uso |
|---|---|
| `GET /capabilities` | Empresa autenticada, permissões e módulos. |
| `GET /conversations/{id}` | Estado atual, departamento e atendente. |
| `GET /conversations/{id}/messages?after_id=0` | Até 100 mensagens posteriores ao ID informado. |
| `POST /commands` | Enviar mensagem ou criar oportunidade. |

Resposta por WhatsApp:

```http
POST /api/v1/integrations/commands
X-Client-Id: CLIENT_ID
Authorization: Bearer SECRET
Idempotency-Key: EVENT_ID:reply
Content-Type: application/json

{"type":"message.send","conversation_id":123,"body":"Recebemos sua solicitação."}
```

Criação de oportunidade, com valor em centavos:

```json
{
  "type": "opportunity.create",
  "conversation_id": 123,
  "title": "Interesse comercial",
  "value": 150000
}
```

Use `Idempotency-Key: EVENT_ID:opportunity`. Uma chave repetida com o mesmo corpo devolve o resultado anterior; repetida com conteúdo diferente retorna HTTP 409. HTTP 202 significa que o comando foi aceito, não que a mensagem já foi entregue ao WhatsApp.

## 7. Homologação

Checklist mínimo:

- [ ] host autorizado;
- [ ] módulo de automações habilitado;
- [ ] motor ainda no modo Interno;
- [ ] receptor `message.received` ativo;
- [ ] HMAC validado com o corpo bruto;
- [ ] `event_id` armazenado para deduplicação;
- [ ] credencial exclusiva do cliente criada;
- [ ] permissões mínimas selecionadas;
- [ ] `GET /capabilities` retorna a empresa esperada;
- [ ] conversa consultada pertence ao cliente correto;
- [ ] evento repetido não gera resposta duplicada;
- [ ] erro no n8n resulta em resposta não-2xx e nova tentativa;
- [ ] comando de teste usa conversa/número de homologação;
- [ ] logs não contêm Secrets, segredo HMAC ou corpo sensível desnecessário.

O botão **Testar conexão sem enviar mensagem** envia `automation.test` com o header `X-FeliTalk-Test: true`. Ele não cria conversa, não envia WhatsApp e não altera o motor. A tela registra horário, HTTP, latência e resultado do último teste.

## 8. Ativar o motor externo

Depois da homologação, selecione **Externo / n8n** e salve. O sistema exige:

- `automation_advanced` habilitado;
- receptor ativo para `message.received` ou `*`;
- host do receptor ainda autorizado.

Com o motor externo, a mensagem continua sendo persistida no FeliTalk, mas a regra automática local não é executada. O n8n passa a ser responsável por decidir a ação.

## 9. Monitoramento

Em **Automações**, os cards mostram receptores publicados, taxa de sucesso das últimas 24 horas, alertas e heartbeat dos workers. Em **Entregas e alertas**, é possível filtrar entregas, ver tentativas, HTTP, latência e motivo técnico, cancelar pendências, reenviar falhas finais e resolver alertas.

O reenvio zera a contagem operacional da entrega e a coloca novamente na fila. O `event_id` permanece o mesmo; portanto, o n8n deve deduplicá-lo. Corpos de mensagens, respostas HTTP e segredos não aparecem na central operacional.

Comandos de diagnóstico:

```text
php artisan messaging:status
php artisan messaging:probe ORGANIZATION_ID
```

`messaging:probe` não chama o n8n e não envia WhatsApp; apenas verifica o motor interno. Consulte também os logs do worker e as execuções do workflow no n8n.

## 10. Rollback e incidentes

### Workflow com erro

1. Alterar imediatamente o cliente para motor **Interno**.
2. Desativar o receptor se novas entregas puderem causar efeitos incorretos.
3. Inspecionar execuções pendentes no n8n.
4. Verificar efeitos parciais antes de repetir comandos.
5. Corrigir, homologar e só então reativar.

Desativar ou excluir o último receptor de `message.received` enquanto o fluxo está externo restaura o motor interno automaticamente.

### Secret da API perdido ou exposto

1. Desativar a credencial.
2. Marcar **Gerar novo segredo e invalidar o atual**.
3. Copiar o novo valor e atualizar o cofre do n8n.
4. Reativar e testar `GET /capabilities`.

Credenciais podem ter data de expiração e lista exata de IPs permitidos. Lista vazia permite qualquer IP. Use restrição de IP apenas quando o n8n possuir saída fixa. O sistema registra último uso e data da última rotação; uma auditoria diária cria alerta quando faltam até sete dias para o vencimento.

### Segredo HMAC exposto

1. Manter o motor interno ou desativar o receptor.
2. Gerar novo segredo de pelo menos 32 caracteres.
3. Atualizar n8n e FeliTalk de forma coordenada.
4. Testar a assinatura e reativar.

## 11. Respostas e falhas comuns

| Código/sintoma | Causa provável |
|---|---|
| URL recusada | Host não autorizado, URL sem HTTPS ou domínio/caminho inválido. |
| 401 | Client ID ou Secret incorreto, credencial inativa ou Secret já rotacionado. |
| 403 | Permissão ausente ou módulo indisponível. |
| 404 | Conversa não pertence à empresa autenticada. |
| 409 | Idempotency-Key reutilizada com outro conteúdo. |
| 422 ao ativar | Módulo desabilitado ou receptor autorizado de mensagens ausente. |
| 422 ao responder | Conversa sem instância WhatsApp ativa ou payload inválido. |
| Assinatura inválida | Segredo diferente, timestamp expirado ou corpo JSON reserializado. |
| Resposta duplicada | Workflow não deduplicou `event_id` ou não reutilizou a mesma Idempotency-Key. |
| Falha final de entrega | Seis tentativas sem resposta 2xx, erro de TLS, timeout ou indisponibilidade do n8n. |

## 12. Auditoria e segurança

O Super Admin registra as ações:

- `automation.hosts_updated`;
- `automation.engine_updated`;
- `automation.webhook_created`;
- `automation.webhook_updated`;
- `automation.webhook_deleted`;
- `automation.application_created`;
- `automation.application_updated`.

Os registros não armazenam os segredos. Preserve `APP_KEY` em backup seguro: ela é necessária para descriptografar os segredos HMAC existentes.

Boas práticas finais:

- uma credencial por cliente e, preferencialmente, por finalidade;
- menor conjunto possível de permissões;
- rotação periódica e imediata em incidentes;
- nunca registrar tokens, Secrets ou segredos HMAC;
- deduplicação persistente por `event_id`;
- Idempotency-Key determinística por evento e ação;
- consulta do estado atual antes de efeitos financeiros ou envio de mensagens;
- motor interno como modo padrão e de contingência.
