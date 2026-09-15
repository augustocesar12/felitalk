# Evolution Go — esgotamento de conexões PostgreSQL

## Incidente confirmado em 15/09/2026

O Evolution Go falhou ao inicializar o cliente WhatsApp da instância `28e6971b-71aa-4421-afc8-cd4640a83a40` porque seu banco de autenticação PostgreSQL recusou novas conexões:

```text
failed to create container
failed to upgrade database
failed to check if version table is up to date
pq: sorry, too many clients already
```

Efeito observado: `/instance/connect` retorna sucesso antes da conclusão do processo em background; depois, `/instance/qr` retorna que não há QR e `/instance/pair` informa que não conseguiu inicializar o cliente. O 400/500 é consequência, não a causa raiz.

## Diagnóstico seguro e somente leitura

Execute no PostgreSQL correto, com credencial autorizada:

```sql
SHOW max_connections;
SHOW superuser_reserved_connections;

SELECT count(*) AS connections_in_use
FROM pg_stat_activity;

SELECT datname, usename, application_name, state, count(*) AS connections
FROM pg_stat_activity
GROUP BY datname, usename, application_name, state
ORDER BY connections DESC;

SELECT pid, datname, usename, application_name, client_addr,
       state, backend_start, state_change
FROM pg_stat_activity
ORDER BY backend_start;
```

Confirmar também:

- quantas réplicas/processos do Evolution Go estão ativos;
- o banco apontado por `POSTGRES_AUTH_DB` e se todas as réplicas usam o destino esperado;
- limites mínimo/máximo e tempo ocioso do pool suportados pela versão instalada;
- sessões antigas, ociosas ou crescendo continuamente;
- memória disponível antes de considerar aumento de `max_connections`.

## Correção

Dimensione o conjunto para que `réplicas × máximo do pool por réplica`, somado a migrações, administração e outros serviços, permaneça abaixo de `max_connections`. Preserve margem operacional de aproximadamente 20–30%. Reduza pools excessivos ou número de processos, corrija vazamentos/sessões ociosas e considere PgBouncer quando houver muitas conexões curtas.

Encerrar sessões, reiniciar serviços ou alterar `max_connections` muda o ambiente e exige autorização, alvo confirmado e plano de rollback. Reiniciar isoladamente pode liberar conexões, mas não elimina a causa e não deve ser tratado como correção definitiva. Não aumente `max_connections` sem avaliar RAM e custo por conexão.

## Validação após a correção

1. Confirme que a contagem está abaixo do limite e permanece estável.
2. Confirme nos logs que o cliente da instância é criado sem erro de banco.
3. Faça uma única solicitação de QR ou pairing.
4. Valide `LoggedIn=true` após a leitura pelo WhatsApp.
5. Monitore contagem de conexões e erros por pelo menos um ciclo operacional.

Este runbook documenta o diagnóstico; nenhuma ação no servidor, aaPanel, Evolution Go ou PostgreSQL foi executada durante o desenvolvimento local.
