# Portal Escolar - Central WhatsApp

Painel Laravel para atendimento escolar com filas por departamento, atribuicao de conversas e integracao com Evolution Go.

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

- uma organizacao ativa
- um usuario administrador inicial
- departamentos base para entrada publica e solicitacoes internas
- horarios padrao de atendimento
- templates de sistema
- um template manual de acolhimento
- uma resposta rapida inicial no departamento padrao

Carga demo com instancia, contatos e conversas:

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

Variaveis opcionais para customizar a seed de implantacao:

```env
STARTER_ORGANIZATION_NAME="Minha Empresa"
STARTER_ORGANIZATION_LEGAL_NAME="Minha Empresa LTDA"
STARTER_ORGANIZATION_DOCUMENT="12.345.678/0001-99"
STARTER_ORGANIZATION_EMAIL="contato@empresa.com.br"
STARTER_ORGANIZATION_PHONE="5511999999999"
STARTER_ORGANIZATION_WEBSITE="https://empresa.com.br"
STARTER_ADMIN_NAME="Administrador"
STARTER_ADMIN_EMAIL="admin@empresa.com.br"
STARTER_ADMIN_PASSWORD="troque-esta-senha"
STARTER_ADMIN_PHONE="5511999999999"
STARTER_DEFAULT_DEPARTMENT_NAME="Secretaria"
STARTER_SECONDARY_DEPARTMENT_NAME="Financeiro"
STARTER_INTERNAL_DEPARTMENT_NAME="Solicitacoes internas"
```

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
QUEUE_CONNECTION=database
OPENAI_TRANSCRIPTION_ENABLED=true
OPENAI_TRANSCRIPTION_AUTOMATIC=false
OPENAI_TRANSCRIPTION_QUEUE=transcriptions
```

Adicione ao `crontab` do usuario proprietario do projeto, substituindo os
caminhos absolutos:

```cron
* * * * * flock -n /tmp/atendimento-transcriptions.lock bash -lc 'cd /caminho/absoluto/do/projeto && /caminho/do/php artisan queue:work database --queue=transcriptions --stop-when-empty --tries=3 --timeout=180 --no-interaction' >> /caminho/absoluto/do/projeto/storage/logs/transcription-worker.log 2>&1
```

O cron pode levar ate um minuto para iniciar. O processo termina assim que nao
existirem mais transcricoes pendentes. O `flock` impede que duas execucoes
trabalhem na mesma fila ao mesmo tempo.

Exemplo minimo de `.env` para VPS sem Redis:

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
QUEUE_CONNECTION=sync

EVOLUTION_WEBHOOK_SECRET=defina_um_segredo_forte
```
