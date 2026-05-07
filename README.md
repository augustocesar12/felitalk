# Portal Escolar - Central WhatsApp

Painel Laravel para atendimento escolar com filas por departamento, atribuicao de conversas e integracao com Evolution Go.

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

Carga base de organizacao, departamentos e usuarios:

```bash
php artisan db:seed
```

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
