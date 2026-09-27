# Envio múltiplo de anexos — inventário e implementação

## Inventário anterior à alteração

O composer aceitava um único `input[type=file]` sem `multiple`. O JavaScript lia somente `files[0]`, enviava o arquivo no campo `attachment` e esperava uma única mensagem na resposta. O endpoint `POST /conversations/{conversation}/attachments` validava um arquivo, criava uma `ConversationMessage`, armazenava um `ConversationAttachment` e enviava essa unidade pelo provider.

A validação existente já separava imagem, documento, áudio e vídeo, com MIME/extensões e limites por categoria em `config/attachments.php`. `ConversationAttachmentService` calculava o tamanho real, corrigia extensão pelo MIME, gravava no storage privado e vinculava organização, conversa, departamento, instância e mensagem.

Cada mensagem outbound já possuía status, external ID e payload próprios. `ConversationMessageController` enviava diretamente quando o event engine estava desabilitado ou publicava `message.send_requested` quando habilitado. Meta Cloud API, Evolution API e Evolution Go recebiam sempre uma mensagem/anexo por chamada. Falhas eram registradas na própria mensagem; o retry manual aceitava somente mensagens outbound com status `failed`. O retry automático recusava mensagens entregues, em envio ou com resultado incerto.

A galeria e os downloads consultavam `ConversationAttachment` com isolamento de organização e histórico de departamentos. OCR e transcrição eram vinculados ao anexo; os disparos automáticos aplicavam-se somente a anexos inbound elegíveis e verificavam entitlements. O upload outbound não alterava esses fluxos. `ConversationPermissionService::canReply` protegia o envio e os controllers de anexos aplicavam tenant e ACL na leitura.

## Implementação

O campo do composer agora permite múltipla seleção. A tela mantém a ordem escolhida, mostra nome e tamanho, permite remover um item ou limpar a seleção e aceita seleções adicionais até os limites configurados.

O contrato unitário permanece disponível no campo `attachment` e conserva a mesma resposta. Lotes usam `attachments[]`. O backend rejeita a mistura dos dois contratos, valida todos os arquivos antes de persistir qualquer mensagem e aplica:

- limite individual já existente por categoria;
- `ATTACHMENT_BATCH_MAX_FILES`, padrão 10;
- `ATTACHMENT_BATCH_MAX_TOTAL_MB`, padrão 100 MB.

Após a validação, cada arquivo é persistido e enviado sequencialmente. Para cada item são criados uma `ConversationMessage` e um `ConversationAttachment`. O payload da mensagem registra UUID do lote, índice zero-based, posição humana e quantidade total. A legenda é aplicada somente ao primeiro arquivo, evitando repetir o texto em todas as mensagens.

Cada resultado contém mensagem, status e feedback próprios. Uma rejeição do provider não interrompe os itens seguintes. Mensagens entregues preservam seu external ID e não entram no retry; mensagens `failed` continuam exibindo o botão individual `Reenviar`. Uma falha de storage que impeça a persistência mantém o arquivo correspondente selecionado no composer; itens já persistidos são removidos da seleção.

O lote não cria endpoint de provider, payload coletivo ou tabela nova. Meta Cloud API, Evolution API e Evolution Go continuam usando os serviços unitários existentes. Galeria, auditoria por mensagem, ACL, tenant isolation, OCR e transcrição continuam baseados nos mesmos registros.

## Operação

O limite total da aplicação não aumenta automaticamente `post_max_size`, `upload_max_filesize` ou limites do proxy. A infraestrutura deve aceitar valor superior ao lote configurado, incluindo overhead de multipart. Valores da aplicação devem permanecer iguais ou inferiores aos limites efetivos do host e dos providers.

Não há migration. O endpoint existente foi ampliado de forma compatível. Nenhum deploy foi realizado nesta entrega.

## Validação local

- suíte PHP completa: 596 testes, 3.235 assertions e zero falhas;
- cobertura específica: sucesso integral, ordem, falha parcial, bloqueio de retry de item entregue, retry do item com falha, quantidade, tamanho total, limite individual e isolamento entre tenants;
- providers: lote exercitado em Meta Cloud API, Evolution API e Evolution Go nativo com uma chamada por arquivo;
- JavaScript existente: 8 testes aprovados;
- build Vite e Pint aprovados;
- validação local sem navegador, credenciais reais ou chamadas aos providers.

## Próxima entrega independente

Reações do WhatsApp permanecem fora deste escopo. A próxima entrega deve definir persistência ligada à mensagem original, recebimento, troca/remoção, idempotência, eventos fora de ordem, UI e adapters específicos para Meta e Evolution.
