# Resposta a uma mensagem específica

## Objetivo

Permitir que o atendente responda a uma mensagem específica da conversa e que a citação seja preservada no WhatsApp e na interface do FeliTalk.

O recurso é padrão do FeliTalk. Ele não cria um entitlement próprio e continua submetido às autorizações já aplicadas ao envio de mensagens (`attendance`, provedor habilitado e `attachments` quando houver novo anexo).

## Contrato do FeliTalk

Os endpoints existentes aceitam o campo opcional `reply_to_message_id`:

```text
POST /conversations/{conversation}/messages
POST /conversations/{conversation}/attachments
```

O identificador informado é sempre validado no backend. A mensagem citada deve:

- pertencer à mesma organização;
- estar visível ao usuário no atendimento;
- pertencer ao mesmo canal lógico;
- possuir confirmação do provedor quando a conversa for WhatsApp.

O frontend não envia diretamente um ID externo do provedor. O backend resolve esse dado a partir da mensagem local, evitando referências cross-tenant ou adulteradas.

## Persistência

A tabela `conversation_messages` recebe:

- `reply_to_message_id`: referência local opcional para outra mensagem;
- `reply_to_external_message_id`: identificador da mensagem no provedor.

Um resumo seguro também é mantido em `payload.reply_context` para exibir a citação mesmo se a relação local não estiver mais disponível. A exclusão da mensagem original limpa somente a chave estrangeira local; o contexto histórico e o identificador externo são preservados.

## Provedores

### Meta Cloud API

Texto e mídia usam:

```json
{
  "context": {
    "message_id": "wamid..."
  }
}
```

Mensagens recebidas leem `messages[].context.id`.

### Evolution

O adaptador trata os dois contratos existentes:

- Evolution Go nativo: `quoted.messageId` e, quando conhecido, `quoted.participant`;
- contrato legado: `quoted.key.id` e `quoted.message.conversation`.

Em upload multipart nativo, os campos são `quoted.messageId` e `quoted.participant`.

## Portabilidade para o projeto `etec`

O projeto `etec` deve receber a funcionalidade como uma mudança incremental e independente, nesta ordem:

1. aplicar a migration de contexto de resposta;
2. portar os campos, relacionamento e preview de `ConversationMessage`;
3. portar a resolução tenant-aware de mensagens citadas em `MessageService` e `DepartmentHierarchyService`;
4. portar os DTOs, adapters e implementações Meta/Evolution;
5. portar validação e envio de `reply_to_message_id` no `ConversationMessageController`;
6. portar o preview do compositor, a ação **Responder** e a citação nos bubbles normal e embed;
7. portar a preservação do contexto em retries;
8. executar os testes de contexto de resposta e as regressões de conversas/webhooks.

Arquivos de referência no FeliTalk:

```text
database/migrations/2026_10_02_000001_add_reply_context_to_conversation_messages.php
app/Models/ConversationMessage.php
app/Http/Controllers/ConversationMessageController.php
app/Services/Messaging/InboundMessageDTO.php
app/Services/Messaging/OutboundMessageDTO.php
app/Services/Messaging/Adapters/EvolutionAdapter.php
app/Services/Messaging/Adapters/MetaCloudApiAdapter.php
app/Services/WhatsApp/DepartmentHierarchyService.php
app/Services/WhatsApp/EvolutionGoService.php
app/Services/WhatsApp/MessageService.php
app/Services/WhatsApp/OutboundMessageRetryService.php
app/Services/WhatsApp/WhatsAppCloudApiService.php
resources/views/conversations/show.blade.php
resources/views/conversations/partials/message-bubble.blade.php
resources/views/embed/message.blade.php
public/css/painel.css
tests/Feature/MessageReplyContextTest.php
```

Como os repositórios possuem versões diferentes desses arquivos, a portabilidade deve ser feita por adaptação do diff, não por sobrescrita integral. Nenhuma mudança de licenciamento ou de catálogo de entitlements é necessária no ERPRO.

## Validação operacional

Antes de publicar:

- executar migrations no ambiente de homologação;
- testar texto e anexo citando mensagens de entrada e de saída;
- testar Meta e a variante Evolution usada no ambiente;
- confirmar que uma mensagem de outro tenant é recusada;
- confirmar que retry mantém a citação;
- validar o bubble normal e o embed;
- seguir o processo de release descrito em `docs/operations/production-baseline.md`.
