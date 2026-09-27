# FeliTalk Document Storage V2 — inventário pré-implementação

Inventário levantado em 27/09/2026, antes de alterações no código funcional.
Escopo: anexos de conversa, caminhos de leitura/escrita, fluxos dependentes,
ACL, processamento de mídia, dependência S3 e health probe.

## Modelo e persistência

- `database/migrations/2026_05_06_110000_create_conversation_attachments_table.php`
  cria `conversation_attachments` com `organization_id`, `conversation_id`,
  `conversation_message_id`, `department_id`, `whatsapp_instance_id`,
  `direction`, `media_type`, `mime_type`, `file_size` (unsigned BIGINT),
  `storage_disk` (default `local`), `storage_path`, nomes de arquivo,
  `metadata` JSON e timestamps. Há índices por organização/departamento/direção
  e mensagem/tipo.
- `app/Models/ConversationAttachment.php` aceita os campos acima, converte
  `file_size` para integer e `metadata` para array. Relações: organização,
  conversa, mensagem (FK `conversation_message_id`), departamento, instância,
  OCR e transcrição. Não usa soft deletes.
- `organizations` usa ID numérico. O model tem referência externa do ERPRO, mas
  não há UUID próprio de organização no schema atual. Portanto, o object key
  R2 não pode presumir `organization_uuid`; um UUID aleatório dedicado ao objeto
  é a opção segura sem alterar a identidade da organização.

## Escrita, leitura e serviços

- `app/Services/WhatsApp/ConversationAttachmentService.php` fixa atualmente
  `STORAGE_DISK = 'local'`. Faz upload do painel (`putFileAs`), captura inbound
  (`put`), recuperação de mídia Evolution (`put`), existe/tamanho/leitura ao
  decifrar mídia e constrói caminhos locais com IDs numéricos de organização,
  conversa e mensagem, além de slug derivado do nome. Esse padrão atual contém
  identificadores e não deve ser reutilizado como chave R2.
- O mesmo serviço serializa captura inbound com cache lock e retorna anexo já
  existente em retries, evitando criar registro duplicado nesse fluxo.
- `app/Http/Controllers/ConversationAttachmentController.php` valida conversa,
  organização, visibilidade de departamento e acesso antes de ler. O download
  usa `response()->file`/BinaryFileResponse no disk local para preservar Range
  de áudio/vídeo; em outros disks usa `exists`, `readStream` e `size`. Não usa
  `response()->download` nem `temporaryUrl` hoje. A galeria é query do banco e
  preview/download apontam para a rota autenticada `show`.
- `app/Services/WhatsApp/WhatsAppCloudApiService.php` lê o anexo do disk
  persistido com `get` para upload à Meta.
- `app/Services/WhatsApp/EvolutionGoService.php` lê o disk persistido com
  `get` antes de codificar para Base64. Evolution API e retries usam o mesmo
  conjunto de serviços/outbound; `OutboundMessageRetryService` recarrega
  `attachments` do banco. `TransferNotificationService` chama o serviço de
  anexo antes de enviar anexos relacionados à conversa.
- `app/Services/Payments/PaymentFlowService.php` também cria
  `ConversationAttachment`: QR Code Pix referencia arquivo do disk persistido em
  `ConversationPayment`; comprovante PDF é gravado diretamente em `local`.
  Ambos entram na quota e novos registros devem usar o destino configurado.
- Usos `Storage::disk` em serviços de pagamentos, relatórios e homologações são
  independentes do domínio de anexos e não devem migrar para R2 por acidente.
  O inventário completo localizado fora do domínio de anexos foi:
  `PaymentFlowService` (origem do QR Pix), `AbacatePayService`, `PagBankService`,
  `PagBankConnectService`, `PagBankConnectController` e `ReportController`;
  estes leem/gravam artefatos de pagamento, evidências de homologação ou
  relatórios e não devem usar `ATTACHMENT_STORAGE_DISK`. `SyncMetricsReport` usa
  `storage_path()` para enumerar logs locais, não anexos.

## Fluxos e ACL

- Upload outbound unitário: `ConversationMessageController::storeAttachment`
  autoriza resposta na conversa, valida arquivo, cria mensagem, grava arquivo,
  persiste anexo e tenta envio ao provider. Falha no envio deixa mensagem/anexo
  disponíveis para retry.
- Upload múltiplo: `ConversationMessageController::storeAttachment` valida tipo,
  tamanho por arquivo, quantidade e total do lote; `storeAttachmentBatch` depois
  persiste/envia cada item individualmente. Falha de persistência de um item não
  interrompe os demais, e envio parcial é retornado como 207. A quota deve ser
  reservada para o total antes de iniciar esse loop, convertendo/liberando por
  item para preservar a semântica parcial atual.
- Captura inbound: `ConversationAttachmentService::queueInboundCapture` agenda
  `CaptureInboundConversationAttachment`; a captura baixa mídia do provider e
  registra o arquivo. O lock e a verificação de registro existente protegem
  retries.
- Retry outbound reutiliza os registros de anexo já persistidos. Não deve
  regravar objeto nem reservar quota novamente.
- Galeria e portal administrativo filtram por `organization_id` e departamentos
  visíveis. `show` também verifica que o anexo pertence à conversa da rota, à
  organização do usuário e a departamento visível antes de acessar o objeto.
- Não foi encontrado endpoint explícito de exclusão de anexo. A tabela não tem
  soft delete, mas conversa/mensagem/organização podem remover anexos por
  cascata. Isso pode deixar arquivos órfãos e exige que reconciliação por ledger
  trate a semântica com cuidado; a exclusão física automática não existe hoje.

## OCR e transcrição

- `app/Services/AI/ConversationAttachmentOcrService.php` usa o `storage_disk`
  salvo para `exists` e `get`, depois envia bytes ao provider. Não exige caminho
  físico local.
- `app/Services/AI/ConversationAudioTranscriptionService.php` também usa o disk
  salvo, `exists` e `get`; envia bytes via multipart. Não exige caminho local.
- Jobs `ProcessConversationAttachmentOcr` e
  `ProcessConversationAudioTranscription` recebem IDs e recarregam registros;
  não armazenam caminho local nos payloads.
- Não foi detectada necessidade de arquivo temporário local para OCR/transcrição
  nos caminhos de execução atuais.

## Inventário de APIs de filesystem no repositório

Busca efetuada por `Storage::disk`, `Storage::path`, `BinaryFileResponse`,
`response()->file/download`, `temporaryUrl` e caminhos físicos. No domínio de
anexos, as operações encontradas estão nos serviços/controlador acima. Fora
deles, downloads estão em `PagBankConnectController` e `ReportController`; as
leituras e gravações restantes estão nos serviços de pagamentos/homologação
listados acima. Não há `Storage::path` nem URL temporária para anexos no baseline.
O local usa `response()->file`, os outros disks usam stream autenticado.

## Configuração, dependências e saúde

- `config/filesystems.php` tem `local` privado em `storage/app/private`, `public`
  e `s3` genérico com `throw=false`; não há disk R2 dedicado.
- `config/attachments.php` já contém limites por mídia e lote e o mapeamento
  MIME/extensão. O disk de destino ainda é fixo no serviço e não existe
  `ATTACHMENT_STORAGE_DISK`.
- `.env.example` expõe `HEALTH_STORAGE_REQUIRED=true`; nenhum dos nomes de
  variável R2/quota pedidos existe ainda.
- `app/Services/Operations/ReadinessProbe.php` faz put/exists/delete de um
  objeto temporário com nome UUID no disk default e oculta mensagem de erro na resposta,
  retornando apenas status e latência. Um disk default local não prova que o disk
  usado para novos anexos (R2) está saudável.
- `league/flysystem-aws-s3-v3` não está instalado (`composer show` não o encontra).
  O lockfile só o cita como sugestão opcional do Laravel. O driver S3 exige
  adicionar a dependência direta; `aws/aws-sdk-php` é dependência transitiva do
  adaptador.

## Limites encontrados para quota e reconciliação

- Tamanho confiável é `file_size` em bytes. O tamanho atual da galeria é soma
  SQL dos registros filtrados; não consulta objetos do filesystem.
- Não há estrutura de uso por organização nem quota hoje.
- O upload atual grava o objeto dentro da transação de banco, mas gravação de
  storage não participa do rollback SQL. Será necessário compensar arquivo se
  persistência de anexo/transação falhar.
- Como deletes em cascata removem registros sem hook do filesystem, somar apenas
  anexos existentes no ledger pode deixar de contabilizar objeto órfão após
  exclusão de conversa/mensagem. A operação de exclusão/cascata deve ser revista
  ou o ledger deve manter tombstones/uso não liberado; reconciliação profunda não
  deve ser misturada à rotina cotidiana.

## Histórico e arquivos principais reaproveitáveis

- Commit `c82c81c Add multi-file conversation attachments` está na branch de
  trabalho; a implementação
  multi-anexo e retry devem ser mantidos e estendidos com pré-reserva por lote.
- Reaproveitar `ConversationAttachment::storage_disk/storage_path`, streaming da
  rota autenticada, serviços de envio dos providers, captura inbound idempotente,
  ACL já existente e APIs de filesystem abstraídas pelo Laravel.
- Nenhuma migração de arquivos antigos será executada nesta fase.
