# Filas RabbitMQ e atualizacao em tempo real

## O que cada componente faz

- **RabbitMQ**: broker de jobs do backend. Mantem envios, automacoes e tarefas demoradas fora da requisicao HTTP.
- **Worker Laravel**: processo que consome as filas do RabbitMQ e executa os jobs.
- **Laravel Reverb**: servidor WebSocket oficial do Laravel. Avisa o navegador imediatamente quando uma conversa mudou.
- **Laravel Echo**: cliente JavaScript leve que assina os canais privados do Reverb.
- **`fetch`**: busca o estado autorizado depois do aviso WebSocket e reconcilia por cursor. Continua a cada 10 segundos com socket saudavel e a cada 3 segundos durante degradacao.

RabbitMQ nao substitui WebSocket. O primeiro comunica processos do backend; o segundo atualiza a tela aberta no navegador.

## Isolamento por cliente

O navegador recebe apenas identificadores, nunca o corpo da mensagem pelo WebSocket. Em seguida, busca a mensagem pela rota HTTP existente, que aplica as permissoes normais.

Os canais sao privados:

- `organizations.{empresa}.conversations`: atualiza a lista de atendimentos da empresa.
- `organizations.{empresa}.conversations.{conversa}`: atualiza somente a conversa aberta.

A autorizacao confere empresa, usuario e visibilidade dos departamentos antes de liberar a assinatura.

## RabbitMQ

Crie um usuario e um vhost exclusivos para o FeliTalk. Nao compartilhe o vhost `evolution_go`, apesar de poder utilizar o mesmo container RabbitMQ.

Exemplo dentro do container RabbitMQ:

```bash
rabbitmqctl add_vhost felitalk
rabbitmqctl add_user felitalk 'SENHA_FORTE_GERADA'
rabbitmqctl set_permissions -p felitalk felitalk '.*' '.*' '.*'
```

No servidor atual, o RabbitMQ do Evolution Go publica a porta AMQP do host em `5673`. Portanto, para o Laravel instalado diretamente no host:

```dotenv
QUEUE_CONNECTION=rabbitmq
EVENT_ENGINE_CONNECTION=rabbitmq
RABBITMQ_HOST=127.0.0.1
RABBITMQ_PORT=5673
RABBITMQ_USER=felitalk
RABBITMQ_PASSWORD=SENHA_FORTE_GERADA
RABBITMQ_VHOST=felitalk
```

Mantenha o worker continuamente ativo pelo gerenciador de processos do aaPanel:

```bash
php /www/wwwroot/atendimento.erpro.cloud/.current-release/artisan queue:work rabbitmq --queue=realtime --sleep=1 --tries=1 --timeout=30 --max-time=3600
php /www/wwwroot/atendimento.erpro.cloud/.current-release/artisan queue:work rabbitmq --queue=events --sleep=1 --tries=1 --timeout=180 --max-time=3600
php /www/wwwroot/atendimento.erpro.cloud/.current-release/artisan queue:work rabbitmq --queue=automations --sleep=1 --tries=1 --timeout=180 --max-time=3600
```

Hints:

- O Composer executa `scripts/patch-php-amqplib.php` depois da instalacao. O ajuste e idempotente e evita a incompatibilidade do `stream_select()` do cliente AMQP atual com o PHP do servidor.
- Use os exemplos em `deployment/supervisor/`. Realtime possui dois processos dedicados e nunca espera IA, OCR, transcricao ou relatorios.
- **Auto start** e **auto restart**: habilitados.
- **Run user**: o mesmo usuario PHP do site (`www`).
- **Working directory**: `/www/wwwroot/atendimento.erpro.cloud`.
- `retry_after`/timeout do broker deve ser maior que o maior timeout dos jobs.
- Nao use `sync` em producao; ele faz o webhook aguardar o envio terminar.

## Reverb

Use a porta interna `8081`, pois a porta `8080` ja esta ocupada no servidor atual. Gere valores longos e aleatorios para `REVERB_APP_KEY` e `REVERB_APP_SECRET`.

```dotenv
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=felitalk-production
REVERB_APP_KEY=CHAVE_GERADA
REVERB_APP_SECRET=SEGREDO_GERADO
REVERB_HOST=atendimento.erpro.cloud
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8081
REVERB_ALLOWED_ORIGINS=atendimento.erpro.cloud
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
```

Processo permanente no aaPanel:

```bash
/bin/bash deployment/php83-exec.sh artisan reverb:start --host=127.0.0.1 --port=8081
```

Hints:

- **Processes**: `1`.
- **Auto start** e **auto restart**: habilitados.
- **Run user**: `www`.
- Recarregue o processo com `/bin/bash deployment/php83-exec.sh artisan reverb:restart` depois de publicar codigo/configuracao.

O Nginx deve encaminhar os endpoints WebSocket `/app` e `/apps` para `127.0.0.1:8081`, preservando os cabecalhos `Upgrade` e `Connection`. O TLS permanece no Nginx; o Reverb escuta apenas na interface local.

## Publicacao

```bash
# Antes: localize o composer.phar do host e confirme o mesmo PHP >=8.3 do FPM.
/bin/bash deployment/php83-exec.sh /CAMINHO/VALIDADO/composer.phar install --no-dev --optimize-autoloader
npm ci
npm run build
/bin/bash deployment/php83-exec.sh artisan optimize:clear
/bin/bash deployment/php83-exec.sh artisan config:cache
/bin/bash deployment/php83-exec.sh artisan route:cache
/bin/bash deployment/php83-exec.sh artisan queue:restart
/bin/bash deployment/php83-exec.sh artisan reverb:restart
```

## Verificacao

1. Abra uma conversa em dois navegadores autenticados.
2. Envie uma mensagem do celular.
3. A nova mensagem deve aparecer sem recarregar a pagina.
4. Envie pelo painel e acompanhe `Pendente -> Enviando -> Enviada` automaticamente.
5. Desligue o Reverb por alguns instantes: a reconciliacao degradada deve atualizar conversa e lista em poucos segundos.
