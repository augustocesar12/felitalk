# Área do Cliente — Fase 2A: métricas locais

Esta fase substitui dados demonstrativos por métricas locais confiáveis, sem integrar ERPRO, billing/analytics da Meta ou metering do FeliMeet.

## Camada reutilizável

`App\Services\CustomerUsageMetricsService` centraliza as consultas para uso futuro pela Área do Cliente, por um resumo do Dashboard ou por uma API. O `CustomerAreaController` apenas resolve o período e protege cada bloco com fallback independente.

## Períodos

O seletor controla mensagens e IA:

- últimos 7 dias: hoje e os seis dias anteriores;
- últimos 30 dias: hoje e os 29 dias anteriores;
- últimos 90 dias: hoje e os 89 dias anteriores;
- mês atual: do início do mês até o momento atual.

Usuários, departamentos, canais e storage são snapshots atuais e não mudam com o seletor.

## Timestamp canônico de mensagens

Os providers atuais persistem `received_at` na entrada e `sent_at` na saída. A nova camada usa:

- inbound: `received_at`, com fallback para `created_at` em registros legados;
- outbound: `sent_at`, com fallback para `created_at` em registros legados.

Não há alteração dos dados históricos. Uma única consulta SQL por período aplica um `CASE`, agrupa por `DATE(...)` e `direction` e retorna a série diária e os totais. A tela apenas preenche com zero os dias ausentes; ela não consulta um dia por vez.

## Definições dos snapshots

- **Atendentes utilizados:** todos os usuários ativos gerenciados pela organização, independentemente do papel. Usuários inativos não contam.
- **Departamentos utilizados:** departamentos ativos da organização.
- **Canais utilizados:** instâncias provisionadas e habilitadas (`is_active = true`). Uma instância habilitada, porém desconectada ou em erro, continua consumindo uma posição e aparece como “requer atenção”. Instâncias desabilitadas não contam. `connected` representa saúde, não consumo contratual.
- **Armazenamento:** snapshot real do `StorageQuotaService`, incluindo ocupado, quota operacional local, disponível, percentual e estado. A quota não é apresentada como limite contratado no ERPRO.

Nenhum limite comercial é inferido ou exibido.

## IA

`api_usage_logs` é agregado diretamente no banco, sem carregar logs em memória e sem o limite artificial de 200 registros do relatório atual. As consultas calculam:

- chamadas;
- tokens de entrada, saída e total;
- custo estimado em USD;
- agrupamento por feature;
- agrupamento por modelo.

Features registradas são apresentadas como Resumo, Intenção, Tópico, Sugestão de resposta, Oportunidade, Contexto de venda, OCR, Transcrição e Outros. Consumo com tokens e custo zero é sinalizado como potencialmente parcial porque pode representar um modelo sem preço local conhecido.

## Índices e performance

Não foi criada migration. Os índices existentes incluem:

- `conversation_messages (organization_id, direction, status)` para o recorte tenant/direção;
- `api_usage_logs (organization_id, created_at)` para tenant/período;
- índices tenant/ativo em usuários, departamentos e instâncias.

A expressão canônica de data das mensagens impede um índice simples de cobrir integralmente o filtro temporal. Nesta fase não há evidência de produção que justifique migration adicional; o plano é observar o volume/tempo da consulta antes de considerar índice funcional, coluna canônica persistida ou agregação incremental.

## Permanecem fora do escopo

- plano, entitlements e limites comerciais do ERPRO;
- Portal ERPRO funcional;
- addons, pricing, upgrade, downgrade e checkout;
- billing, custos, analytics e classificação oficiais da Meta;
- metering do FeliMeet;
- novas APIs externas, MCP ou deploy.

Quando o entitlement `whatsapp_meta` existe, os cards Meta permanecem condicionais, mas mostram “Dados da Meta ainda não disponíveis”, sem valores fictícios. Sem o entitlement, esses cards não são renderizados.

Na entrega da Fase 2A, o Dashboard não foi alterado. Qualquer adoção do serviço pelo Dashboard exige decisão explícita porque a semântica de “mensagens hoje” usa `created_at`.

A adoção resumida e autorizada na etapa seguinte está documentada em `docs/dashboard-phase-2b.md`; a métrica de hoje continua usando `created_at`.
