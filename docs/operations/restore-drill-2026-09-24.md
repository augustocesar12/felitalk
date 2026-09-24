# Exercício de backup e restore — 24/09/2026

## Escopo e proteção

Backup de produção criado em `/home/deploy_felitalk/felitalk-restore-20260924`, fora do webroot e com diretório `0700`. O dump MySQL foi gerado com `--single-transaction`, sem senha na linha de comando. O storage privado, `.env`, configuração Nginx e perfis Supervisor foram capturados. O arquivo agregado `snapshot.tar.gpg` usa AES-256, tem permissão `0600` e SHA-256 `8a74664c23893b3053ef159bc54a0cb2323aeb2a46846ece347dd741e9244acb`. A chave foi guardada separadamente em `restore.key`, também `0600`; **essa separação ainda é insuficiente para um backup externo durável**. Nenhum conteúdo sensível foi incluído neste relatório.

Uma primeira cópia de `storage/app` feita com `deploy_felitalk` não tinha acesso a dois diretórios privados e é **inválida**. A cópia completa foi refeita pelo usuário root e seu arquivo foi conferido. Não usar `storage-and-env.tar.gz` do mesmo diretório.

## Restore isolado

O snapshot foi transferido por SSH à estação local e o SHA-256 coincidiu. O dump foi importado numa instância MySQL 8.4 temporária ligada somente a `127.0.0.1:3337`, no banco novo `felitalk_restore_20260924`. O storage foi extraído em uma cópia isolada do código, com `.env` **novo e restrito ao teste**, apontando apenas para esse banco e com fila, email e broadcast locais. A cópia de produção de `.env` permaneceu no backup; não foi ativada na aplicação restaurada.

| Verificação | Resultado |
| --- | --- |
| Importação MySQL em banco novo | PASS |
| Tabelas | 94 |
| Migrations reconhecidas por `artisan migrate:status` | 70, todas com estado `Ran` |
| Tenant existente consultado via Eloquent | 1 organização e 2 usuários |
| Storage restaurado | 91 arquivos em `storage/app` |
| Aplicação inicializa | `/health/live` HTTP 200 |
| Login renderiza | `/login` HTTP 200 após criar diretórios de sessão na cópia isolada |

Nenhuma migration, restauração ou alteração de tenant foi executada no banco de produção. O exercício comprova a restauração técnica dos dados; não testa a entrega de WhatsApp nem a descriptografia de todos os campos com a chave original.

## Política operacional proposta

- Backup MySQL transacional diário e antes de cada deploy; storage persistente diário e antes de mudanças estruturais; `.env` e configurações após cada alteração.
- RPO alvo: 24 horas para a cópia diária; backup pré-deploy para o código e schema. RTO alvo: 4 horas para restaurar banco, storage e configuração em host limpo e redirecionar tráfego, sujeito a exercício cronometrado.
- Retenção alvo: 7 diários, 4 semanais e 3 mensais em armazenamento cifrado externo ao host. Separar chave de cifragem do arquivo de backup e limitar acesso a operadores autorizados.
- O snapshot deste exercício existe no servidor e na estação local, mas **backup externo automático, retenção e teste cronometrado de RTO ainda não estão implementados**. Não tratar o RPO/RTO alvo como SLA comprovado.
- Testar restore isolado mensalmente; registrar checksum, contagem de migrations, health e acesso de tenant sem expor dados pessoais.
