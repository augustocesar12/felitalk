# Atendimento guiado de agendamentos: piloto

O piloto aceita somente eventos da empresa #6 enviados pelo número pessoal de teste configurado em `GUIDED_SCHEDULING_PILOT_PHONE`. O endpoint autenticado é `POST /api/v1/integrations/guided-scheduling/events`, com o mesmo `X-Client-Id` e Bearer Token da credencial n8n que possui `messages:send`. Corpo:

```json
{"conversation_id": 123, "message_id": 456}
```

O FeliTalk confere empresa, conversa, mensagem recebida e remetente a partir do próprio banco. O n8n não decide esses valores. O estado fica em `conversations.metadata.guided_scheduling`. O ID da última mensagem processada impede repetição ou execução fora de ordem. Uma resposta enviada pelo FeliTalk usa chave de idempotência por mensagem recebida. A reserva no ERPRO recebe outra chave estável e só é criada após `CONFIRMAR`.

No workflow de homologação, após a validação HMAC e o filtro `message.received`, encaminhar **todas** as mensagens do piloto para este endpoint antes do classificador de intenções. A primeira mensagem com “agendar” inicia o fluxo; as respostas seguintes são números e datas, por isso o classificador sozinho não consegue reconhecê-las como agendamento. Para outros remetentes, manter o roteiro atual. Usar as credenciais existentes, sem gravar o Bearer no JSON do workflow.

Jornada: serviço → profissional → data → horário → confirmação explícita. `CANCELAR` abandona a jornada; `ATENDENTE` pede atendimento humano. Se o contato não estiver vinculado a um cliente ERPRO, o fluxo encaminha para um atendente antes de criar a reserva. Se o horário ficar ocupado entre consulta e confirmação, pede nova data. A confirmação usa serviço, profissional, preço, horário local e endereço devolvidos pelo ERPRO.

Não ligar um segundo receptor ativo para o mesmo evento antes de verificar se o workflow original e o de homologação enviam respostas duplicadas. Validar primeiro com o remetente de teste e conferir a execução no n8n, a conversa no FeliTalk e o agendamento no ERPRO.
