# Reserva guiada sem cadastro completo (piloto)

## Contrato e comportamento

Em uma organização com `settings.services_automation.guest_booking_enabled = true`, o fluxo individual guiado, ao receber a confirmação explícita, pode criar uma reserva sem `ExternalReference` de cliente. Envia exclusivamente o nome (ou "Cliente WhatsApp") e telefone normalizado do contato da própria organização, além do serviço, profissional e horário escolhidos. Não cria um cadastro de cliente automaticamente. O ERPRO valida disponibilidade e preço do catálogo, grava `agendado` sem `client_id` e sinaliza `customer_link_pending: true`. A equipe pode vincular um cadastro existente ou criar um cadastro pelo aplicativo, preservando o horário. A resposta ao WhatsApp informa que o horário está reservado, não que o cadastro está concluído.

A chave de idempotência continua `guided:<conversation_id>:<message_id>`. Conflito de horário volta à etapa de data. Sem telefone válido permanece o encaminhamento humano. Cadastros já vinculados e organizações sem opt-in mantêm o fluxo anterior. Agendamento em grupo não é alterado.

## Publicação e habilitação

1. Aprovar e publicar primeiro o ERPRO com suporte ao novo contrato; depois FeliTalk; por fim distribuir o aplicativo atualizado. Não habilitar o piloto antes de os dois backends estarem publicados e saudáveis. Não há migration nova.
2. No FeliTalk, manter o receptor compartilhado elegível e o modo operacional já homologado. Não é necessário duplicar o workflow n8n.
3. Habilitar somente a organização de homologação 10, após validar os PRs:

```bash
cd /www/wwwroot/atendimento.felitalk.com.br/current
sudo -u www bash deployment/php83-exec.sh artisan tinker --execute='DB::transaction(function () { $org = \App\Models\Organization::lockForUpdate()->findOrFail(10); $settings = $org->settings ?? []; data_set($settings, "services_automation.guest_booking_enabled", true); $org->update(["settings" => $settings]); });'
```

Verificação sem revelar segredos:

```bash
sudo -u www bash deployment/php83-exec.sh artisan tinker --execute='dump(\App\Models\Organization::whereIn("id", [6,10])->get()->map(fn ($o) => ["id" => $o->id, "guest_booking_enabled" => data_get($o->settings, "services_automation.guest_booking_enabled") === true])->all());'
```

A organização 6 deve permanecer false. Para rollback, execute o mesmo comando de ativação substituindo true por false. Reservas já gravadas continuam válidas; não as apague. Uma conversa anteriormente encaminhada pode precisar ser retomada pela equipe ou testada em nova conversa, sem reconstruir automaticamente o estado anterior.

## Notificações

Reutiliza a fila e entrega existentes para novo agendamento (ver [notificações](guided-booking-notifications.md)). Ativar push apenas para organizações autorizadas: `SCHEDULING_PUSH_ENABLED=true` e incluir 10 em `SCHEDULING_NOTIFICATION_ORGANIZATION_IDS`, sem remover as organizações que já usam a função. Confirmar cadastro do dispositivo, credencial FCM e mapeamento do profissional ao usuário (administradores elegíveis também são destinatários). O lembrete WhatsApp ainda exige vínculo de identidade por ExternalReference; não é liberado para um contato não vinculado. O vínculo manual no app associa a reserva ao cadastro no ERPRO, não cria automaticamente um ExternalReference no FeliTalk.

## Homologação

- Contato sem vínculo confirma serviço, profissional e horário disponíveis: reserva criada, um único horário ocupado, status agendado, nome e telefone presentes, cliente pendente, resposta WhatsApp e push quando configurado.
- Reentrega do mesmo evento: sem segunda reserva. Novo pedido em horário ocupado: conflito e retorno à escolha de data.
- No app: aviso de vínculo pendente, busca ou cadastro preenchidos com dados básicos, seleção explícita do cliente, horário preservado; consulta do cliente não permite acesso a reserva sem vínculo.
- Contato vinculado e organização 6: fluxo anterior preservado.
- Se houver erro de contrato, não repetir a reserva com outro evento antes de conferir a agenda e a operação original.
