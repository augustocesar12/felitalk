# FeliTalk — Onboarding WhatsApp

Status: **IMPLEMENTED / TESTED LOCALLY**. A conexão com Evolution/Meta real não foi executada e permanece **NOT EXTERNALLY VALIDATED**.

## Arquitetura e rotas

| Método | Rota | Controller | Contrato | Adapter |
|---|---|---|---|---|
| POST | `/onboarding/whatsapp/connect` | `WhatsAppOnboardingController::connect` | `MessagingConnectionProvider` | `EvolutionGoProvisioningService` |
| GET | `/onboarding/whatsapp/status` | `WhatsAppOnboardingController::status` | `MessagingConnectionProvider` | `EvolutionGoProvisioningService` |
| POST | `/webhooks/evolution-go/{instance}/{secret}` | `EvolutionGoWebhookController::handle` | webhook assinado da instância | Evolution Go |

O navegador envia `mode=qr` ou `mode=pairing_code`; somente pairing envia `phone`. O backend cria ou reutiliza uma instância local, cria a instância remota quando ainda não há `remote_instance_id`, inicia a conexão e devolve um `ConnectionChallengeDTO`. A interface não interpreta o payload nativo do Evolution.

## Diagnóstico local

O QR podia não aparecer porque o adapter descartava a resposta de `POST /instance/connect` — que pode conter o próprio QR — e fazia imediatamente outro `GET /instance/qr`. Além disso, qualquer falha HTTP em `/instance/qr` e respostas sem QR/código viravam um array vazio e eram devolvidas como HTTP 200. O pairing possuía o mesmo falso sucesso quando `PairingCode` vinha vazio.

Outros defeitos encontrados:

- uma criação remota interrompida deixava a instância local sem ID e a próxima tentativa criava outra instância;
- a normalização acrescentava `55` globalmente, sem configuração de país;
- o polling de status sempre buscava QR mesmo quando o modo era código;
- não havia timeout no navegador, trava de clique, expiração visível nem correlation ID originado no browser;
- logs não distinguiam autenticação, indisponibilidade, conflito, limite, timeout e resposta inválida.

## Evidência recebida de produção em 15/09/2026

Os primeiros logs fornecidos pelo operador mostraram `POST /instance/pair` respondendo HTTP 500 com `failed to initialize client for pairing` e `GET /instance/qr` respondendo HTTP 400 aproximadamente cinco segundos após o connect. O log interno completo do Evolution Go, recebido depois, confirmou a causa raiz da falha de inicialização:

```text
failed to upgrade database: failed to check if version table is up to date:
pq: sorry, too many clients already
```

Portanto, neste incidente o problema não é o telefone informado, a renderização do QR, o AJAX nem o tempo de espera do FeliTalk. O `POST /instance/connect` aceita o comando e inicia a operação em background, mas o cliente da instância `28e6971b-71aa-4421-afc8-cd4640a83a40` não é criado porque o banco PostgreSQL usado pelo Evolution Go esgotou as conexões. Sem cliente inicializado, `/instance/qr` termina sem QR e `/instance/pair` não consegue gerar o código.

O adapter agora aguarda um intervalo inicial configurável e realiza no máximo duas tentativas do desafio. Somente erros transitórios entram nesse retry: 408, 429, 5xx e respostas conhecidas de “aguarde/cliente ainda não inicializado”. Autenticação, instância inexistente e outros 4xx continuam falhando imediatamente. A espera total permanece abaixo do timeout do navegador nas configurações padrão.

Os dois desafios continuaram falhando mesmo após o retry no provider implantado. A release oficial Evolution Go 0.7.2 registra uma correção para a inicialização do pairing, e o adapter mantém a consulta a `/instance/status` antes do pairing para compatibilidade. Entretanto, atualizar a versão não corrige por si só o incidente atual: primeiro é necessário normalizar a capacidade/pool de conexões do PostgreSQL. O adapter também deixou de considerar `Connected=true` suficiente: somente `LoggedIn=true` representa WhatsApp autenticado.

Se todas as tentativas terminarem em `challenge_pending`, a resposta final passa a ser `provider_initialization_failed` e deixa de orientar o usuário a repetir indefinidamente. A próxima ação operacional é corrigir o esgotamento de conexões conforme [evolution-go-postgres-connections.md](operations/evolution-go-postgres-connections.md); depois, validar a versão do Evolution Go e repetir uma única homologação controlada.

## Contrato do provider

`MessagingConnectionProvider` oferece criação, status, QR, pairing e renovação de QR. O desafio normalizado contém:

```json
{
  "challenge_type": "qr|pairing_code",
  "qr_code": "data URI, base64 normalizado ou URL",
  "pairing_code": "código normalizado",
  "expires_at": "ISO-8601",
  "provider_status": "connecting"
}
```

`EvolutionGoProvisioningService` mantém os endpoints já definidos pelo projeto: `POST /instance/create`, `POST /instance/connect`, `POST /instance/pair`, `GET /instance/qr` e `GET /instance/status`. Cabeçalhos de autenticação continuam `apikey` e `instanceId`.

## Estados

`not_created → creating → awaiting_pairing → connected`. Falhas geram `error`; desafio vencido gera `expired`. Uma instância `connected` não recebe novo desafio. Instâncias locais sem ID remoto são reutilizadas na próxima tentativa.

## Telefone

O adapter recebe somente dígitos, como já exigido pelo contrato local. `WHATSAPP_DEFAULT_COUNTRY_CODE` e `WHATSAPP_LOCAL_NUMBER_LENGTHS` controlam a regra local. Com configuração brasileira padrão, `17996655079`, `+5517996655079` e `5517996655079` resultam em `5517996655079`. O `+` não é adicionado ao payload.

## Erros, segurança e observabilidade

Erros possuem categoria, operação, status HTTP, código do provider e indicador de retry. A UI recebe mensagem segura e a referência `correlation_id`. O mesmo ID segue no cabeçalho `X-Correlation-ID` até o provider. Logs contêm organização, instância, provider, operação, status, código, duração e timestamp; token, segredo e QR bruto não são registrados.

O browser aborta connect após 20 s e polling após 12 s. Há trava de clique no frontend, lock por organização no backend, limite de rota e retry somente por ação consciente do usuário. O desafio expira por padrão em 300 s e pode ser renovado sem recarregar a página.

Para acomodar a inicialização assíncrona do provider, o backend usa `EVOLUTION_GO_CHALLENGE_INITIAL_DELAY_MS=1000`, `EVOLUTION_GO_CHALLENGE_RETRY_ATTEMPTS=2` e `EVOLUTION_GO_CHALLENGE_RETRY_DELAY_MS=1000`. Não existe retry infinito.

## Troubleshooting

1. Localize a tentativa pelo `correlation_id` exibido na UI.
2. Confira `error_category`, `operation`, `http_status` e `provider_code` no log.
3. `configuration`: revisar URL/chave global; `authentication`: revisar credenciais da instância; `not_found`: recriar/reconciliar instância; `rate_limit`, `timeout` ou `unavailable`: aguardar e tentar novamente; `invalid_response`: comparar a versão/contrato real do provider.
4. Nunca copie token, segredo ou QR para tickets/logs.
5. Para `failed to initialize client` acompanhado de `pq: sorry, too many clients already`, interrompa novas tentativas e siga o runbook de PostgreSQL. Reiniciar o Evolution Go sem corrigir pool/capacidade tende a produzir apenas recuperação temporária.

## Testes locais

A matriz automatizada cobre QR retornado no connect, pairing, três formatos de telefone, telefone inválido, timeout, HTTP 401/403/404/409/429/500, JSON inválido, QR vazio, pairing vazio, instância ausente, criação remota interrompida, reutilização da instância, conexão já ativa e expiração.
