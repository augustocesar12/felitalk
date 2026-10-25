# G0.4-A.3 — Resolução concorrente de conversas

Base: `b5a3490059461a99dd679bb313ecd049ce57a03b`; branch
`codex/governor-g04a3`. O SHA definitivo, checksum, auditoria do pacote e
resultados Linux ficam no manifesto externo da release. Este documento não
autoriza publicação nem substitui os gates do runbook G0.3/G0.4-A.1.

## Diagnóstico reproduzido

No b5, duas execuções do probe HTTP Evolution real em MySQL 8.4.3,
REPEATABLE READ, produziram, cada uma: 1 contato, 2 conversas, 2 inbounds,
2 intenções e 2 chamadas fake. Não existia unicidade de conversa ativa;
essa restrição universal também impediria históricos/fluxos legítimos.
`contacts` já tem unicidade `(organization_id, phone)`.

Os controllers Meta/Evolution já envolvem resolução, inbound e evento em
transação. Entretanto, as consultas normais de conversas usavam snapshots.
Um lock no contato sem leituras correntes posteriores não resolve o problema.
O fallback `firstOrCreate` de contato novo e o `refresh` da conversa também
voltavam ao snapshot antigo: o teste real demonstrou HTTP 500 nesses pontos.

## Correção localizada

- `ConversationService`: valida tenant, abre transação aninhada quando já há
  webhook, bloqueia a linha do contato por tenant/PK, consulta conversas
  abertas/encerradas com `FOR UPDATE` e preserva `usesSameChannelAs`.
- O objeto sincronizado é devolvido sem `refresh` consistente obsoleto;
  a relação da instância é atualizada no próprio objeto.
- `ContactService`: somente em colisão de unicidade, recupera o contato pela
  mesma identidade tenant/telefone usando leitura corrente. Outros erros não
  são engolidos e não há busca por telefone sem organização.
- Reabertura inbound recebe identidade nova do ciclo de recepção existente:
  duas mensagens enfileiradas reutilizam a primeira intenção mesmo em OFF.
  A reabertura pelo painel continua limpando a identidade anterior.

Não há nova migration, constraint, endpoint, política, retry outbound ou
CLI de intenções órfãs. Menus continuam vindo dos departamentos. Não mudou a
ordem global do processador, nem ERPRO, entitlements, n8n ou fluxos comerciais.

O lock é por contato, não por organização/instância. Ele dura até o commit
externo do webhook, que também preserva inbound/evento atomicamente. A parte
serializada inclui as operações já existentes desse webhook; medir no runtime
alvo antes de extrapolar capacidade. Consultas `FOR UPDATE` podem adquirir
next-key locks em RR conforme índice/plano; não se promete contenção zero.
Deadlock/timeout desfaz a transação; os dois controllers permitem no máximo
três tentativas da transação inbound completa, ainda antes do provider.
A necessidade foi demonstrada por deadlock ocasional entre contatos distintos
em RR, além do deadlock controlado. Ao esgotar o limite, retorna erro para
redelivery do inbound original. Não há reenvio de outbound incerto. Exceções
PDO/deadlock no Evolution não imprimem SQL com bindings em logs.

## Validação reproduzível

`ConversationCreationAtomicMySqlTest` usa schema novo `felitalk_g04a3`,
`G04A3_MYSQL=1`, loopback, fixtures sintéticas e PHPs independentes. Recusa
schema previamente migrado. O worker entra nos endpoints HTTP autenticados
reais e sincroniza ANTES do lock, depois da leitura inicial do contato:
assim também exercita snapshots antigos e contato inicialmente inexistente.

A matriz tem 56 cenários: RR/RC; contatos novos/existentes; OFF/SHADOW/ENFORCE;
Meta/Evolution; replay; quatro mensagens; instâncias do mesmo canal; canais
distintos; tenants/contatos distintos; menu OFF; motor externo; fluxo interno
ativo; conversa aberta; reaberturas dentro/fora de 24h; alteração concorrente
de departamento/responsável; rollback; timeout; deadlock InnoDB real induzido
exclusivamente no worker de teste. O deadlock é recuperado pela transação
limitada; rollback não concorrencial e timeout persistente são recuperados
reapresentando o mesmo inbound no teste, sem inventar chave outbound.

Para o mesmo ciclo externo elegível, o critério é 1 conversa, todos os
inbounds legítimos, 1 intenção inicial e 1 chamada fake. O fake recusa envio
dentro de transação e `Http::preventStrayRequests` impede transporte real.
Atalhos internos mantêm respostas próprias, não são menus externos.
Seleção válida/inválida, painel, falha pré-provider e `delivery_uncertain`
continuam cobertos pela suíte de recepção existente.

Logs JSON incluem tempo acumulado das leituras de lock bem-sucedidas,
resolução e transação externa. Tempo de transação inclui a barreira artificial;
não representa carga ou capacidade produtiva. Timeout não entra no tempo de
lock bem-sucedido; permanece explícito no status HTTP e tempo de request.

O workflow novo `governor-validation.yml` só atende PR para main, verifica
checkout do SHA exato do head, tem `contents: read`, sem credenciais
persistidas, ambiente Prod, secrets produtivos ou job de deploy. Executa
PHP/JS/build/Pint/lint/Composer/POSIX e as quatro regressões opt-in anteriores
mais esta matriz, em MySQL 8.4 e MariaDB 10.11.16 descartáveis. O workflow
`main.yml` de publicação não foi alterado: PR não executa seu job deploy;
push/merge em main continua exigindo bloqueio operacional prévio.

## Operação e riscos residuais

Leitura autorizada em 25/10/2026 identificou MariaDB **10.11.16** produtivo,
não MySQL 8.4. Por isso a validação isolada inclui também essa versão MariaDB.
O teste de EXPLAIN mantém a exigência do índice seletivo; quando o MariaDB
escolhe rowid filtering, confirma o índice efetivamente usado no filtro via
EXPLAIN JSON, em vez de exigir o formato textual de um único índice MySQL.
As duas migrations Governor ainda não estavam aplicadas. As coletas de
schema/tamanho não substituem backup, avaliação de DDL ou locks privilegiados.

P0 de criação só pode ser fechado funcionalmente com matriz e regressão
aprovadas. Publicação continua NO-GO sem backup recente recuperável,
controle exclusivo da janela, Supervisor/cron/parada graciosa, DDL/locks,
OFF na candidata e compatibilidade dos workflows ativos n8n. Saúde c53 não
comprova runtime da candidata. Não usar o pacote b5 como se tivesse o reparo.

P1: contenção por contato e plano/next-key locks em volume real; crash entre
intenção e evento requer inspeção da intenção original, não retry cego.
P1: auditoria npm apontou dependências de desenvolvimento vulneráveis; não
houve upgrade de pacotes nesta correção. Nenhum `delivery_uncertain` foi
reenviado, nenhum contato real recebeu mensagem e APC não foi iniciado.
