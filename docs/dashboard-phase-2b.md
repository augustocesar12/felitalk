# Dashboard — Fase 2B: resumo local de uso

Esta fase mantém o Dashboard como superfície operacional e adiciona um bloco secundário e compacto depois de **Atendimentos recentes**. O detalhamento continua na Área do Cliente.

## Elementos preservados

- fila e cards críticos;
- novos atendimentos e tendência operacional;
- resumo de hoje;
- saúde dos canais Meta/Evolution;
- atendimentos recentes;
- semântica existente de mensagens de hoje baseada em `created_at`.

## Resumo adicionado

### Mensagens — últimos 7 dias

Reutiliza `CustomerUsageMetricsService::messages()` e, portanto, a definição canônica da Fase 2A:

- inbound: `received_at`, fallback `created_at`;
- outbound: `sent_at`, fallback `created_at`.

Uma consulta SQL agrega por data e direção. O Dashboard mostra somente os totais e sete pares de barras pequenas. O link **Ver detalhes** abre `/customer-area?period=7d`.

### IA — mês atual

O método leve `CustomerUsageMetricsService::aiSummary()` executa uma única consulta agregada e retorna somente chamadas, tokens, custo estimado USD e indicador de custo possivelmente parcial. O Dashboard não solicita breakdown por feature ou modelo.

Sem registros no mês, o card mostra **Nenhum consumo de IA no mês**, sem destacar custo zero. **Ver consumo** abre `/customer-area?period=current_month`.

### Storage

Reutiliza o snapshot do `StorageQuotaService`. Em estado normal, aparece de forma discreta. `warning`, `strong_warning` e `blocked` recebem destaque operacional progressivo. A quota é identificada como operacional local, não como limite contratado pelo ERPRO.

## Consultas adicionais por abertura do Dashboard

- mensagens de 7 dias: uma agregação por data/direção;
- IA do mês: uma agregação, sem carregar logs;
- storage: snapshot existente, incluindo seu controle de uso e exclusões pendentes.

Não são consultados 30/90 dias, breakdown de IA, modelos, custos/classificações Meta ou limites comerciais. Cada um dos três resumos possui fallback independente para não impedir o carregamento do restante do Dashboard.

## Responsividade

O bloco usa três colunas em desktop e uma coluna abaixo de 992 px. As sete barras de mensagens permanecem compactas, sem gráfico detalhado ou dependência JavaScript.

## Fora do escopo

- ERPRO, planos, limites comerciais e addons;
- Portal ERPRO;
- billing, analytics e classificação Meta;
- metering FeliMeet;
- migrations, tabelas, APIs externas e deploy.

Uma evolução futura pode considerar alertas comerciais após a sincronização de limites do ERPRO e alertas operacionais de reuniões após existir uma fonte local confiável. Nenhuma dessas possibilidades foi implementada nesta fase.
