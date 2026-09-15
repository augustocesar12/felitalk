# Relatório formal de intervenção — Evolution Go

**Data:** 15/09/2026  
**Ambiente:** produção — stack Docker `evolutiongo`  
**Escopo autorizado:** análise e correção do PostgreSQL/Evolution Go e do RabbitMQ relacionado  
**Instância afetada:** `28e6971b-71aa-4421-afc8-cd4640a83a40`

## Resumo executivo

O onboarding por QR Code e código numérico falhava porque o Evolution Go não conseguia inicializar o cliente WhatsApp. A causa raiz confirmada foi o esgotamento das conexões do PostgreSQL de autenticação causado por conexões ociosas não liberadas pela API.

Também foi identificada uma falha independente no RabbitMQ: o worker Laravel consultava a fila `automations` continuamente, mas ela não existia no vhost `felitalk`. A mesma configuração do worker exigia ainda as filas `default` e `transcriptions`, igualmente ausentes.

As duas condições foram corrigidas. A homologação real posterior exibiu um QR Code válido no FeliTalk, e as consultas de status/QR passaram a responder HTTP 200.

## Evidências anteriores à intervenção

### PostgreSQL

- `max_connections`: 100;
- conexões observadas: 105;
- 96 sessões `idle` em `evogo_auth`, originadas do contêiner da API (`172.19.0.4`);
- sessão ociosa mais antiga: aproximadamente 6 dias e 22 horas;
- sessão ociosa mais recente: aproximadamente 20 horas;
- `idle_session_timeout`: desativado (`0`);
- erro produzido: `pq: sorry, too many clients already`.

O padrão coincide com o vazamento de pools/conexões descrito publicamente para o Evolution Go durante ciclos de início e reconexão.

### RabbitMQ

- vhost `felitalk`: existente;
- usuário da aplicação: com permissões de configuração, escrita e leitura;
- filas existentes: `events` e `realtime`;
- filas esperadas e ausentes: `automations`, `default` e `transcriptions`;
- efeito: exceção `basic.get ... not_found` aproximadamente uma vez por segundo.

### n8n

O trecho analisado não indicou falha no n8n. O Redis persistiu snapshots com sucesso, o worker concluiu execuções e o PostgreSQL do n8n apresentou checkpoints normais. Ele utiliza um banco separado do PostgreSQL do Evolution Go.

## Alterações realizadas

### 1. Proteção contra sessões ociosas

Foi configurado `idle_session_timeout = 5min` para o papel `evolution_go` nos bancos:

- `evogo_auth`;
- `evogo_users`.

A configuração é aplicada a novas sessões e impede que conexões abandonadas permaneçam indefinidamente no banco.

### 2. Saneamento das conexões vazadas

Foram encerradas exclusivamente as 96 sessões `idle` da aplicação originadas de `172.19.0.4`. Nenhuma transação ativa foi encerrada e nenhum dado foi removido.

Resultado imediato: redução de 105 para 9 conexões totais.

### 3. Reinício isolado

Foi reiniciado somente o contêiner `evolution_go_api`, às 14:17:51 no horário exibido pelo painel. PostgreSQL, RabbitMQ, n8n principal e worker n8n não foram reiniciados.

### 4. Filas RabbitMQ

Foram declaradas como duráveis, não exclusivas e sem exclusão automática no vhost `felitalk`:

- `automations`;
- `default`;
- `transcriptions`.

As filas existentes `events` e `realtime` foram preservadas.

## Validações posteriores

| Validação | Resultado |
|---|---|
| `idle_session_timeout` em nova sessão | `5min` |
| Conexões totais após reinício e teste | 13 |
| Sessões Evolution Go ociosas | 4 em `evogo_auth` e 3 em `evogo_users` |
| Geração real do QR no FeliTalk | aprovada; QR exibido |
| `/instance/status` | HTTP 200 repetidamente |
| `/instance/qr` | HTTP 200 repetidamente |
| Webhook Evolution Go → FeliTalk | HTTP 200 |
| Filas exigidas pelo worker | cinco presentes e duráveis |
| Erro repetitivo `no queue 'automations'` após a criação | não voltou a aparecer na janela observada |

O estado WhatsApp permanece aguardando leitura do QR pelo usuário. A geração foi homologada; autenticação final (`LoggedIn=true`) depende do escaneamento no aparelho.

## Riscos residuais e recomendações

1. O timeout é uma mitigação de produção. A correção definitiva depende de uma versão do Evolution Go que feche/reutilize corretamente os pools PostgreSQL.
2. A imagem está configurada como `latest`. Recomenda-se testar e fixar uma versão conhecida antes de futuras atualizações, evitando mudança não controlada de imagem.
3. Monitorar `pg_stat_activity` e alertar antes de 70–80% de `max_connections`.
4. Confirmar depois de pelo menos 24 horas que as sessões ociosas continuam limitadas e são encerradas após cinco minutos.
5. Não aumentar `max_connections` sem análise de memória; isso mascararia o vazamento sem corrigi-lo.
6. Incorporar a declaração das filas à automação de implantação para não depender de criação manual em ambientes novos.

## Integridade e segurança

Nenhuma credencial, senha, chave de API, segredo de webhook ou conteúdo do QR foi incluído neste relatório. Nenhum volume, banco, fila existente ou mensagem foi excluído.

