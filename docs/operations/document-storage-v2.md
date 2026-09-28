# Document Storage V2 — R2 e quotas

Status: **Implementation: COMPLETE**. **Production R2 validation: PENDING**.
Nenhum deploy ou cópia de arquivos antigos foi executado. O inventário prévio está em
[`document-storage-v2-inventory.md`](document-storage-v2-inventory.md).

## R2 PRODUCTION VALIDATION: PENDING

- [ ] credenciais em `shared/.env`
- [ ] migrations `000001` e `000002` aplicadas pelo release
- [ ] `storage:r2-smoke`
- [ ] `storage:reconcile` inicial
- [ ] `health:ready`
- [ ] quota habilitada
- [ ] `ATTACHMENT_STORAGE_DISK=r2`
- [ ] restart dos workers pelo procedimento operacional
- [ ] upload controlado
- [ ] preview/download
- [ ] OCR
- [ ] transcrição
- [ ] multi-anexo
- [ ] inbound real
- [ ] deletion outbox/retry observado

Esta pendência é operacional e não bloqueia o desenvolvimento B2B. O checklist
não deve ser exibido na interface do cliente final.

## Arquitetura

- `ATTACHMENT_STORAGE_DISK` seleciona somente onde novos anexos são gravados.
  Cada `conversation_attachments.storage_disk` continua sendo a autoridade para
  leitura. Registros antigos `local` e registros novos `r2` convivem.
- `AttachmentStorageService` centraliza acesso genérico ao filesystem e URLs
  temporárias. A rota de leitura aplica tenant, conversa e ACL de departamento
  antes de consultar o objeto ou assinar URL. Arquivos locais mantêm
  `BinaryFileResponse` e suporte Range; R2 usa GET assinado com validade de 2 a
  5 minutos, valor padrão de 3 minutos.
- Bucket e objetos são privados. O endpoint R2 usa o endpoint S3 da conta, sem
  `r2.dev` ou domínio público.
- Chaves usam `organizations/{storage_uuid}/attachments/{yyyy}/{mm}/{uuid}.{ext}`.
  `storage_uuid` é aleatório, único e separado do ID numérico da organização;
  nome, contato, telefone e identificador comercial não entram na chave.
- Retries outbound reutilizam o anexo persistido. Captura inbound reutiliza o
  lock e a verificação existentes. Nenhum retry gera uma segunda chave para o
  mesmo registro.
- QR Code Pix e comprovantes gerados que criam `ConversationAttachment` usam o
  mesmo disk e ledger. Outros artefatos de pagamento continuam nos disks atuais.
- OCR e transcrição leem bytes pelo disk indicado no registro. Não dependem de
  caminho físico local e não baixam arquivos R2 permanentemente.

## Quotas

- `organization_storage_usages` mantém `used_bytes`, `reserved_bytes`, UUID de
  storage e data da última reconciliação. Bytes são inteiros.
- `StorageQuotaResolver` usa hoje `ConfigStorageQuotaResolver` e
  `STORAGE_DEFAULT_QUOTA_GB`. É apenas um limite técnico padrão; nenhum slug ou
  entitlement do ERPRO foi criado.
- O bloqueio de quota fica desativado por padrão no código até que o ledger seja
  reconciliado; a configuração de exemplo mostra `true` para instalações novas.
- Upload reserva espaço sob transação e `lockForUpdate`. Upload em lote reserva
  o total antes do primeiro item e confirma ou libera cada parcela à medida que
  mantém a semântica atual de falha parcial.
- Após a escrita, o registro de anexo e a conversão de reserva em uso efetivo
  participam da transação de banco. Se a persistência falhar, o objeto é
  compensado. Se a exclusão compensatória falhar, a quota fica contabilizada
  como usada e um log sanitizado registra a falha.
- A galeria administrativa mostra usado, disponível e percentual: normal abaixo
  de 80%, aviso de 80% a 89%, aviso forte de 90% a 99%, bloqueio em 100%. Nenhum
  arquivo é removido automaticamente.
- Não há endpoint de exclusão de anexo. Mensagens removidas pelo painel continuam
  sendo exclusões lógicas e preservam o anexo. Exclusões físicas feitas pelos
  models de attachment, mensagem, conversa ou organização registram primeiro uma
  linha em `attachment_deletion_outbox`; cascades do banco não são usados como
  fonte de eventos.

## Classes de arquivo e estados recuperáveis

- Upload explícito do usuário, mídia inbound e arquivos internos que criam
  `ConversationAttachment` consomem a mesma quota. A entrega não cria bypass
  comercial para QR Pix ou comprovante.
- Artefatos técnicos que não criam `ConversationAttachment`, como o marcador do
  smoke R2 e fontes temporárias já mantidas pelo domínio de pagamentos, não
  entram no ledger comercial.
- Mensagens inbound guardam em `payload.media_capture` os estados `pending`,
  `captured`, `quota_blocked`, `provider_failed` ou `storage_failed`, com número
  e horário das tentativas. Quota bloqueada encerra o retry automático curto;
  falha do provider mantém o retry limitado do job existente.
- `php artisan attachments:retry-pending --type=inbound --organization_id=ID`
  enfileira uma tentativa controlada das mídias `quota_blocked`. O lock por
  tenant e mensagem e a busca por attachment existente tornam a operação
  idempotente.
- O scheduler Laravel executa `attachments:retry-pending --limit=100` a cada
  hora, com `withoutOverlapping`. O comando continua disponível para retomada
  operacional direcionada e não cria polling agressivo nem cron adicional.
- QR Pix e comprovantes guardam `payload.internal_media`. Falha de quota deixa a
  mensagem em `failed`, com `quota_blocked`, referência ao pagamento e nenhuma
  simulação de attachment. O mesmo comando, com `--type=generated`, regenera ou
  reutiliza o attachment e não duplica mensagens ou objetos.

## Exclusão assíncrona e quota

- `attachment_deletion_outbox` não possui FK para organização. Assim, disk,
  path, UUID opaco, bytes, motivo, estado e tentativas sobrevivem à exclusão do
  tenant e aos cascades.
- Eventos `deleting` dos models registram a intenção antes do `DELETE`; eventos
  `deleted` enfileiram o job somente depois da operação, usando callback de
  commit quando houver transação. Exclusões em lote feitas diretamente por
  `query()->delete()` não disparam eventos Eloquent e devem passar por um
  serviço de domínio antes de serem introduzidas na aplicação.
- Ao excluir uma organização, além dos objetos conhecidos é persistida uma
  tombstone de prefixo para `organizations/{storage_uuid}` em cada disk
  relevante. O prefixo deriva somente do UUID opaco do ledger.
- A quota permanece em `used_bytes` enquanto a outbox estiver `pending`,
  `processing` ou `failed`. Só é reduzida após a remoção física confirmada; uma
  segunda execução encontra objeto ausente ou tombstone concluída e termina sem
  descontar novamente.
- `storage:reconcile` soma os attachments existentes e os bytes de tombstones
  ainda não concluídas. Portanto, uma exclusão pendente não cria espaço falso.
  `reserved_bytes` continua reservado exclusivamente para gravações em curso.
- `php artisan attachments:retry-deletions --limit=100` reenvia tombstones
  vencidas. Falhas preservam a referência, incrementam tentativas, registram
  apenas a classe sanitizada do erro e aplicam novo atraso.
- O scheduler Laravel executa esse retry a cada quinze minutos, com
  `withoutOverlapping`. Ele usa o único `schedule:run` de produção; não exige
  worker ou cron de sistema adicional.

## Variáveis de ambiente

Configure no `.env` compartilhado do release. Os valores de credencial abaixo
ficam somente no gerenciador de secrets/ambiente de produção e nunca neste
repositório:

```dotenv
ATTACHMENT_STORAGE_DISK=r2
R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
R2_BUCKET=
R2_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
R2_REGION=auto
STORAGE_QUOTA_ENABLED=true
STORAGE_DEFAULT_QUOTA_GB=25
```

`R2_ACCESS_KEY_ID` e `R2_SECRET_ACCESS_KEY` devem pertencer à credencial
Object Read & Write já criada, limitada ao bucket usado pelo FeliTalk. Não use
`AWS_*` compartilhadas por outros sistemas. Não adicione URL pública, custom
domain, nem `r2.dev`.

## Ativação em produção

1. Antes do release, leia [`production-baseline.md`](production-baseline.md) e o
   relatório de restore mais recente
   ([`restore-drill-2026-09-24.md`](restore-drill-2026-09-24.md)). Faça a revisão
   e o deploy normal via GitHub Actions/releases imutáveis. Não publique por FTP
   e não rode `deployment/bootstrap-cutover.sh`.
2. Antes de criar uploads R2, configure as quatro credenciais/identificação do
   bucket em `shared/.env`, mantendo temporariamente
   `ATTACHMENT_STORAGE_DISK=local` e `STORAGE_QUOTA_ENABLED=false` durante o
   primeiro backfill do ledger. Enquanto desativado, uploads continuam sendo
   contabilizados e reservas são mantidas, mas o limite não bloqueia.
3. Rode `php artisan storage:r2-smoke`. O comando grava um marcador aleatório,
   lê de volta e apaga o próprio objeto. Ele não lista o bucket nem imprime
   endpoint, token ou segredo.
4. Rode `php artisan storage:reconcile`. Para validar tenant individual, rode
   `php artisan storage:reconcile --organization=ID`, usando o ID interno da
   organização. A saída e o log mostram bytes anterior/calculado e diferença,
   sem dados de contato. O comando consulta os registros do banco, não enumera
   objetos R2.
5. Compare o resultado com o backup/relatório operacional de storage disponível.
   Só depois da reconciliação inicial, defina
   `STORAGE_QUOTA_ENABLED=true` e `STORAGE_DEFAULT_QUOTA_GB=25` (ou o valor
   operacional aprovado). A quota inicial é por organização e ainda não vem do
   ERPRO.
6. Altere `ATTACHMENT_STORAGE_DISK=r2` em `shared/.env` e aplique a mudança por
   release/execução validada do workflow. Recarregue workers conforme o
   procedimento normal, pois eles mantêm configuração em memória.
7. Confirme `/health/ready` e `php artisan health:ready --json`. O health probe
   grava, verifica e limpa um arquivo curto no disk configurado para novos
   anexos; ele não lista o bucket.
8. Faça um upload controlado pela aplicação. Verifique no registro do anexo
   somente `storage_disk=r2`, a existência/preview pela rota autenticada e o
   valor da quota. Não compartilhe uma URL temporária em logs ou tickets.

## Smoke test seguro

```bash
php artisan storage:r2-smoke
php artisan health:ready --json
php artisan storage:reconcile --organization=ID
```

`storage:r2-smoke` usa prefixo `_smoke/` e UUID aleatório e remove o objeto no
`finally`. Se o delete falhar, registra apenas etapa e classe da exceção; não
oculta o código de saída de falha. Não use listagem completa do bucket como
readiness ou teste cotidiano.

## Rollback e convivência

- Para parar de criar objetos R2, volte `ATTACHMENT_STORAGE_DISK=local` e aplique
  a configuração pelo processo de release. Isso não altera `storage_disk` de
  anexos já gravados; eles continuam sendo lidos do R2.
- Mantenha credenciais R2 e acesso ao bucket enquanto houver registros com
  `storage_disk=r2`. Removê-los quebra preview, download, OCR e transcrição desses
  anexos.
- Não copie arquivos antigos nesta fase. Uma migração operacional futura deve
  copiar, verificar tamanho/checksum, alterar disk/path apenas depois do sucesso
  e manter procedimento de retorno.
- Rollback de código usa somente o symlink do release conforme baseline. Não
  reverta automaticamente esta migration nem remova a tabela de quota. Nenhum
  deploy foi feito como parte desta tarefa.
