# Diagnostico de Preparacao para Producao

## Escopo revisado

Esta revisao concentrou os pontos de maior risco antes da publicacao:

- responsividade global do layout e tabelas
- duplicidade de inicializacao do DataTables
- pagina tecnica de metricas do servidor visivel somente para administradores
- seed minimo de implantacao
- revisao obrigatoria de templates antes de salvar
- regras de permissao principais dos modulos administrativos

## Tempo de execucao e gargalos esperados

O sistema ainda roda majoritariamente em renderizacao server-side do Laravel. Para um unico cliente com poucas instancias WhatsApp, a estrutura deve performar bem, desde que:

- filas sejam usadas para envio/reenvio de mensagens e e-mails
- o worker de fila fique sempre ativo em producao
- logs sejam rotacionados
- anexos fiquem fora de `public` e sejam servidos por rota autenticada, como ja foi desenhado
- relatórios limitem recortes grandes ou sejam paginados/exportados de forma assíncrona no futuro

Pontos mais sensíveis:

- `reports.index` carrega mensagens e eventos dos atendimentos do recorte. Hoje há limite de 300 conversas, adequado para MVP, mas deve virar consulta agregada se o volume crescer.
- telas com DataTables client-side ficam boas para centenas de linhas, mas milhares de registros devem migrar para processamento server-side.
- anexos armazenados localmente exigem monitoramento de disco e backup.

## Metricas em tempo real

Foi adicionada a pagina:

`/admin/server-metrics`

Visibilidade:

- apenas usuario com role `admin`

Indicadores:

- status e latencia local do banco
- uso aproximado de CPU/processamento do servidor
- memoria RAM total/usada/livre do servidor
- memoria PHP atual e pico da aplicacao
- uso de disco/armazenamento no volume da aplicacao
- ambiente, debug, versao PHP/Laravel, fila e cache
- grafico atualizado a cada 5 segundos

Observacao:

- carga media do sistema pode aparecer como indisponivel no Windows, pois `sys_getloadavg` nem sempre esta disponivel nesse ambiente.
- CPU e memoria do servidor dependem de recursos do sistema operacional. No Linux sao lidos em `/proc`; no Windows o sistema tenta usar `wmic`. Se o provedor bloquear esses comandos, o card aparece como indisponivel sem interromper o painel.

## Seed de implantacao

Seed recomendado para producao:

```bash
php artisan db:seed
```

Por padrao, o `DatabaseSeeder` agora executa apenas:

```php
ProductionStarterSeeder
```

Ele cria:

- uma organizacao
- um unico usuario administrador
- departamentos iniciais para entrada publica e solicitacoes internas
- horarios basicos de atendimento para esses departamentos
- templates padrao de e-mail e WhatsApp
- um template manual de acolhimento
- uma resposta rapida inicial no departamento padrao

Variaveis opcionais para customizar:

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

Para carregar dados de demonstracao antigos:

```env
SEED_DEMO_DATA=true
```

## Regras de negocio revisadas

- Empresa, instancias e templates continuam restritos a admin/gestor conforme regra atual.
- Metricas tecnicas do servidor ficaram restritas somente a admin.
- Anexos seguem a regra de visibilidade dos atendimentos/departamentos.
- Chamados/tickets continuam visiveis para admin, gestor e departamentos habilitados.
- Templates automaticos seguem chave de sistema e canal, evitando dois templates ativos com a mesma chave/canal por organizacao.
- Templates manuais de WhatsApp ficam sem chave de sistema e podem ser usados no chat.

## Ajustes aplicados na responsividade

- `#main-wrapper` agora respeita largura real quando sidebar esta aberta ou oculta.
- a inicializacao do DataTables foi centralizada no layout global.
- a Central WhatsApp deixou de ter uma configuracao propria de DataTables, evitando comportamento diferente após auto-refresh.
- tabelas continuam com quebra de texto e linhas mais altas para preservar conteudo em telas estreitas.

## Checklist antes de publicar

- `APP_KEY` preenchida com chave valida gerada por `php artisan key:generate`
- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL` com o dominio final
- `QUEUE_CONNECTION` configurado e worker ativo
- Evolution Go com webhook definitivo
- Brevo API configurado e testado
- backup do banco configurado
- rotina de limpeza/backup de anexos definida
- SSL ativo no dominio
- senha inicial do admin alterada no primeiro acesso
