# FeliTalk

Aplicação SaaS multi-tenant de atendimento, integrada ao ERPRO para licenciamento e à Evolution/Meta para canais WhatsApp. O módulo escolar permanece por compatibilidade.

## Operação de produção

- Domínio canônico: `https://atendimento.felitalk.com.br`.
- Consulte `docs/operations/production-baseline.md` para filas, scheduler e readiness.
- O procedimento de backup e o exercício de restore estão em `docs/operations/restore-drill-2026-09-24.md`.
- O deploy versionado usa `deployment/deploy-release.sh`, releases por SHA, `shared/.env`, `shared/storage` e o symlink `current`. A preparação inicial exige a troca controlada do root Nginx e dos processos existentes.
- `messaging:health` é separado de `/health/ready`; uma entrega incerta deve ser investigada antes de qualquer retry.

## Modulos principais

- Central WhatsApp com filas, atribuicao, transferencia, encerramento e anexos.
- Atendimento interno com solicitacoes internas e chamados tecnicos separados.
- Modulo de chamados com status, notificacao ao cliente, ambiente/local e equipamento/etiqueta.
- Inventario tecnico com baixa de estoque vinculada a tickets.
- Notificacoes internas no portal, com tentativa de popup nativo do navegador quando permitido.
- Tratamento de contato compartilhado no WhatsApp, com opcao de criar contato a partir da mensagem.

## Documentacao no sistema

- `Conta e Ajuda > Ajuda`: manual funcional tela a tela.
- `Conta e Ajuda > Ajuda > Roadmap de Relatorios`: backlog do modulo de analytics e SLA.
- `Conta e Ajuda > Ajuda > Diagnostico de Producao`: checklist tecnico para publicacao.

## Requisitos

- PHP 8.3+
- Composer
- Node.js 20+
- MySQL ou SQLite

## Setup local

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
npm install
npm run build
```

## Seeders

Carga inicial de implantacao:

```bash
php artisan db:seed
```

Ela cria:

- somente a conta global de Super Admin configurada no `.env`
- nenhum cliente, organizacao, departamento ou usuario de cliente

Carga demo opcional com organizacao, usuarios, instancia, contatos e conversas
(execute somente em ambiente de desenvolvimento):

```bash
php artisan db:seed --class=SchoolSupportDemoSeeder
```

Usuarios padrao:

- `admin@etec.test`
- `gestor@etec.test`
- `secretaria@etec.test`
- `coordenacao@etec.test`
- `financeiro@etec.test`
- `administrativo@etec.test`
- `responsavel.coordenacao@etec.test`
- `responsavel.secretaria@etec.test`
- `direcao@etec.test`
- `viewer@etec.test`

Senha padrao:

```txt
password
```

Variaveis obrigatorias da seed de implantacao (`STARTER_ADMIN_PHONE` e opcional):

```env
STARTER_ADMIN_NAME="Super Admin"
STARTER_ADMIN_EMAIL="superadmin@empresa.com.br"
STARTER_ADMIN_PASSWORD="use-uma-senha-forte-e-unica"
STARTER_ADMIN_PHONE="5511999999999"
```

O seeder le esses valores por `config/initial_setup.php`, portanto funciona tambem
com `php artisan config:cache`. A carga demo nunca e executada pelo `db:seed` padrao.

## Webhook Evolution Go

Endpoint:

```txt
POST /webhooks/evolution-go
```

O webhook exige segredo compartilhado. Configure no `.env`:

```env
EVOLUTION_WEBHOOK_SECRET=defina_um_segredo_forte
```

Envie o segredo em um destes headers:

- `X-Webhook-Secret: seu_segredo`
- `Authorization: Bearer seu_segredo`

## Deploy

Para deploy via GitHub:

- aponte o site para a pasta `public`
- nao versione `.env`
- nao versione arquivos gerados de `bootstrap/cache`
- rode os comandos abaixo apos atualizar o codigo

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### Transcricao de audio sob demanda

Para transcrever somente quando um usuario clicar no botao da conversa, use uma
fila exclusiva que inicia pelo cron e encerra quando estiver vazia:

```env
QUEUE_CONNECTION=rabbitmq
OPENAI_TRANSCRIPTION_ENABLED=true
OPENAI_TRANSCRIPTION_AUTOMATIC=false
OPENAI_TRANSCRIPTION_QUEUE=transcriptions
```

Adicione ao `crontab` do usuario proprietario do projeto, substituindo os
caminhos absolutos:

```cron
* * * * * flock -n /tmp/atendimento-transcriptions.lock bash -lc 'cd /caminho/absoluto/do/projeto && /caminho/do/php artisan queue:work rabbitmq --queue=transcriptions --stop-when-empty --tries=3 --timeout=180 --no-interaction' >> /caminho/absoluto/do/projeto/storage/logs/transcription-worker.log 2>&1
```

O cron pode levar ate um minuto para iniciar. O processo termina assim que nao
existirem mais transcricoes pendentes. O `flock` impede que duas execucoes
trabalhem na mesma fila ao mesmo tempo.

Exemplo de `.env` para VPS sem Redis, com RabbitMQ e workers provisionados:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://seu-dominio.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=seu_banco
DB_USERNAME=seu_usuario
DB_PASSWORD=sua_senha

SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=rabbitmq
EVENT_ENGINE_CONNECTION=rabbitmq
EVENT_ENGINE_ENABLED=true
BROADCAST_CONNECTION=null
REALTIME_BROADCAST_ENABLED=false

EVOLUTION_WEBHOOK_SECRET=defina_um_segredo_forte
```

Configure também credenciais do RabbitMQ e workers. O modo AJAX não remove filas
assíncronas. Consulte `docs/operations/phase25-homologacao.md` e
`deployment/production-ajax.env.example`. Não use `sync` como padrão produtivo.
