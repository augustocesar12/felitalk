# Roadmap de Relatorios e Analise de Dados

## Objetivo

Consolidar uma camada de analytics para a central de atendimento, cobrindo operacao diaria, SLA, produtividade, tickets internos, qualidade e leitura executiva.

---

## Fase 1 - Operacional e SLA

Prioridade: alta

Status: concluida na primeira versao operacional.

Entregue no portal:
- filtros por periodo, departamento, situacao e origem
- cards de volume, saude do SLA, atrasos, risco, sem responsavel e fora do horario
- linha temporal de volume diario
- fila critica priorizada
- resumo por departamento com saude do SLA e tempo medio de primeira resposta
- ranking de SLA por atendente
- listagem completa dos atendimentos do recorte

### 1. Volume de atendimentos por periodo
- Objetivo: medir carga operacional
- Filtros: periodo, departamento, origem, tipo de atendimento
- Metricas:
  - total de atendimentos
  - abertos
  - aguardando
  - encerrados
  - reabertos
- Visual ideal:
  - cards
  - linha temporal por dia

### 2. SLA de primeira resposta por departamento
- Objetivo: saber quais setores estao cumprindo prazo
- Filtros: periodo, departamento, status
- Metricas:
  - no prazo
  - em risco
  - atrasados
  - tempo medio ate primeira resposta
- Visual ideal:
  - cards
  - tabela analitica
  - barras por departamento

### 3. SLA de primeira resposta por atendente
- Objetivo: avaliar fila e resposta individual
- Filtros: periodo, departamento, atendente
- Metricas:
  - prazos cumpridos
  - atrasos
  - tempo medio de resposta
- Visual ideal:
  - ranking
  - tabela

### 4. Atendimentos sem responsavel
- Objetivo: identificar gargalos de atribuicao
- Filtros: periodo, departamento
- Metricas:
  - quantidade sem responsavel
  - tempo medio sem dono
- Visual ideal:
  - cards
  - lista de excecoes

### 5. Atendimentos fora do horario
- Objetivo: entender impacto fora do expediente
- Filtros: periodo, departamento, origem
- Metricas:
  - total fora do horario
  - percentual sobre o total
- Visual ideal:
  - card
  - barras por horario

---

## Fase 2 - Produtividade e Fluxo

Prioridade: alta

Status: iniciada.

Entregue no portal:
- card de tempo medio de resolucao
- card de respostas enviadas pelos atendentes
- card de transferencias entre departamentos e atendentes
- tabela de produtividade por atendente com carga, encerramentos, respostas enviadas e medias
- ranking das principais rotas de transferencia entre departamentos
- ranking das principais transferencias entre atendentes

### 6. Produtividade por atendente
- Objetivo: medir volume e carga de trabalho
- Filtros: periodo, departamento, atendente
- Metricas:
  - atendimentos assumidos
  - atendimentos encerrados
  - respostas enviadas
  - tempo medio por atendimento
- Visual ideal:
  - ranking
  - tabela comparativa

### 7. Transferencias entre departamentos
- Objetivo: mapear fluxo operacional
- Filtros: periodo, departamento origem, departamento destino
- Metricas:
  - total de transferencias
  - principais rotas
  - setores que mais encaminham
  - setores que mais recebem
- Visual ideal:
  - tabela
  - matriz origem x destino

### 8. Transferencias entre atendentes
- Objetivo: entender redistribuicao interna
- Filtros: periodo, departamento
- Metricas:
  - total de transferencias
  - atendentes que mais recebem
  - atendentes que mais repassam
- Visual ideal:
  - tabela
  - ranking

### 9. Tempo medio de resolucao
- Objetivo: acompanhar eficiencia da operacao
- Filtros: periodo, departamento, tipo, prioridade
- Metricas:
  - tempo medio
  - mediana
  - picos
- Visual ideal:
  - cards
  - boxplot futuro
  - tabela

---

## Fase 3 - Interno, Tickets e Suporte

Prioridade: alta

### 10. Solicitacoes internas por departamento
- Objetivo: medir demanda interna da instituicao
- Filtros: periodo, setor solicitante, setor destino
- Metricas:
  - total
  - abertas
  - encerradas
  - atrasadas
- Visual ideal:
  - cards
  - barras por setor

### 11. Chamados / tickets por area tecnica
- Objetivo: controlar operacao de TI, suporte e infraestrutura
- Filtros: periodo, departamento tecnico, prioridade
- Metricas:
  - total de chamados
  - backlog
  - SLA vencido
  - tempo medio de resolucao
- Visual ideal:
  - cards
  - tabela operacional
  - ranking por setor

### 12. Tickets por prioridade
- Objetivo: monitorar criticidade da fila
- Filtros: periodo, departamento
- Metricas:
  - baixa
  - normal
  - alta
  - urgente
- Visual ideal:
  - donut
  - barras empilhadas

---

## Fase 4 - Contatos, Alunos e Perfil da Demanda

Prioridade: media

### 13. Atendimentos por tipo de contato
- Objetivo: entender quem mais demanda o canal
- Filtros: periodo, tipo de contato
- Metricas:
  - aluno
  - responsavel
  - candidato
  - colaborador
  - comunidade
- Visual ideal:
  - donut
  - cards

### 14. Atendimentos por turma
- Objetivo: ver concentracao de demanda academica
- Filtros: periodo, turma
- Metricas:
  - total por turma
  - reaberturas por turma
- Visual ideal:
  - barras
  - tabela

### 15. Atendimentos por tag
- Objetivo: analisar temas operacionais
- Filtros: periodo, tag
- Metricas:
  - total por tag
  - setores mais relacionados
- Visual ideal:
  - ranking
  - tabela

---

## Fase 5 - Qualidade e Auditoria

Prioridade: media

### 16. Reaberturas
- Objetivo: detectar resolucao incompleta
- Filtros: periodo, departamento
- Metricas:
  - total de reaberturas
  - percentual sobre encerrados
- Visual ideal:
  - card
  - linha temporal

### 17. Atendimentos com muitas transferencias
- Objetivo: detectar friccao operacional
- Filtros: periodo, departamento
- Metricas:
  - quantidade de transferencias por atendimento
  - ranking de casos criticos
- Visual ideal:
  - tabela de excecao

### 18. Falhas de envio
- Objetivo: acompanhar estabilidade do provedor
- Filtros: periodo, instancia, tipo
- Metricas:
  - mensagens falhas
  - anexos falhos
  - retries
  - sucessos apos retry
- Visual ideal:
  - cards
  - linha temporal
  - tabela por instancia

---

## Fase 6 - Anexos e Storage

Prioridade: media

### 19. Anexos por tipo
- Objetivo: entender uso de documentos, audio, imagem e video
- Filtros: periodo, departamento, atendente
- Metricas:
  - volume por tipo
  - quantidade total
  - tamanho total
- Visual ideal:
  - cards
  - donut
  - barras

### 20. Uso de armazenamento
- Objetivo: apoiar governanca do storage
- Filtros: periodo, departamento
- Metricas:
  - espaco total
  - espaco por tipo
  - maiores consumidores
- Visual ideal:
  - cards
  - ranking

---

## Fase 7 - Executivo e BI

Prioridade: media

### 21. Painel executivo
- Objetivo: dar visao consolidada para direcao
- Metricas:
  - volume total
  - SLA consolidado
  - departamentos com maior demanda
  - tickets abertos
  - reaberturas
  - fora do horario
- Visual ideal:
  - dashboard executivo

### 22. Heatmap de horario
- Objetivo: identificar picos de demanda
- Filtros: periodo, departamento, origem
- Visual ideal:
  - heatmap dia x hora

### 23. Funil operacional
- Objetivo: medir conversao do fluxo
- Etapas:
  - entrou
  - triado
  - assumido
  - respondido
  - encerrado
- Visual ideal:
  - funil

---

## Sugestao de ordem de implementacao

### Sprint 1
- volume por periodo
- SLA por departamento
- SLA por atendente
- sem responsavel
- fora do horario

### Sprint 2
- produtividade por atendente
- transferencias entre departamentos
- tempo medio de resolucao
- solicitacoes internas por setor

### Sprint 3
- tickets por area tecnica
- tickets por prioridade
- reaberturas
- falhas de envio

### Sprint 4
- contatos por tipo
- turma
- tag
- anexos e storage

### Sprint 5
- painel executivo
- heatmap
- funil
- exportacoes CSV/Excel

---

## Roadmap de automacao futura

- notificacao automatica quando SLA do atendente entrar em risco
- notificacao automatica quando SLA do departamento vencer
- escalonamento para responsavel
- escalonamento para gestor
- abertura de incidente interno para backlog critico
- resumo por IA dos atendimentos atrasados
