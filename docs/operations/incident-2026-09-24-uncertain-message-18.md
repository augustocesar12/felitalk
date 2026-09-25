# Incidente operacional: envio incerto 18 (24/09/2026)

## Estado observado

- Tenant 1, conversa 1, mensagem outbound 18, provider `evolution_go`.
- `domain_events.id=11`, tipo `message.send_requested`, status `failed`, classe `Illuminate\Http\Client\ConnectionException`.
- Mensagem em `sending`, `delivery_uncertain=true`, sem `external_message_id`.
- Um `failed_job` `ProcessDomainEvent` em `rabbitmq@events` no instante da falha. Nenhuma entrega de automação vinculada foi encontrada.
- `messaging:health` retornou `attention_required` com um evento falho, uma mensagem incerta e uma mensagem `sending` antiga.
- O endpoint de status da Evolution Go exige ID externo. Esse ID não está registrado no FeliTalk. A tela de logs do container não apresentou histórico suficiente para comprovar a entrega ou sua ausência.

**Conclusão C: o resultado externo continua desconhecido.** Não foi executado retry, reenvio, `messaging:resolve skip` ou alteração da mensagem em produção. A falha de conexão pode ter ocorrido depois de o provider receber o pedido.

## Conciliação posterior

1. Consultar o histórico da instância no provider ou no dispositivo associado, usando janela de tempo, destinatário e conteúdo **sem copiar payloads para tickets**.
2. Registrar a evidência em incidente interno. Se houver entrega comprovada, anotar o ID externo. Se houver prova de ausência, registrar como não enviado. Se a prova permanecer insuficiente, manter o estado incerto.
3. Após publicação do mecanismo administrativo e com evidência conclusiva, usar `messaging:reconcile` com `--operator`, `--evidence` e `--confirm`; `delivered` exige `--external-id`. O comando registra auditoria, atualiza mensagem/evento na mesma transação e não transmite WhatsApp.
4. Não usar `queue:retry all` nem `messaging:resolve retry` para `message.send_requested`. O `failed_job` histórico deve ser preservado para investigação; não o reenfileirar.

Até a conciliação, `messaging:health` deve continuar apontando atenção. Isso é deliberado.
