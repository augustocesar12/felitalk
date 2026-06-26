# Plano de Tutorial Guiado da Plataforma

## Objetivo

Implementar um tutorial guiado de plataforma inteira, com foco em onboarding, configuracao inicial, operacao diaria e modulos avancados.

O tutorial nao deve ficar restrito ao fluxo de cobranca. Ele deve ajudar perfis diferentes a entender:

- como configurar a operacao
- como atender conversas
- como usar modulos auxiliares
- como acompanhar resultados e diagnosticos

## Principios

- O tutorial deve ser modular, nao um tour unico e obrigatorio.
- Cada perfil deve ver apenas o que faz sentido para sua permissao.
- O usuario deve poder iniciar, pausar, retomar, pular e reiniciar um tutorial.
- O tutorial deve funcionar por contexto de tela e por objetivo operacional.
- O estado do progresso deve ser persistido.

## Mapa Atual da Plataforma

### Atendimento

- Central WhatsApp
- Anexos
- Chamados
- Inventario
- Relatorios e SLA

### Cadastros

- Alunos
- Contatos
- Pessoas internas
- Atendentes

### Configuracoes

- Empresa
- Instancias WhatsApp
- Departamentos
- Templates
- Solicitacoes LGPD
- Metrica do servidor

### Conta e ajuda

- Meu perfil
- Ajuda

## Jornadas do Tutorial

### 1. Onboarding inicial do administrador

Objetivo: deixar a plataforma pronta para operar.

Passos principais:

- conhecer a navegacao principal
- configurar empresa
- cadastrar ou editar instancia WhatsApp
- testar comunicacao
- configurar mensagens automaticas
- criar departamentos
- cadastrar atendentes
- validar templates

### 2. Preparacao operacional

Objetivo: preparar dados e regras antes do atendimento em producao.

Passos principais:

- cadastrar contatos
- cadastrar alunos
- cadastrar pessoas internas
- revisar departamentos publicos e internos
- configurar SLA
- configurar modulos de chamados
- configurar cobranca e produtos quando aplicavel

### 3. Operacao diaria do atendimento

Objetivo: ensinar o fluxo real de atendimento.

Passos principais:

- abrir central WhatsApp
- usar filtros
- iniciar nova conversa
- assumir atendimento
- responder mensagem
- usar templates
- anexar arquivo
- transferir departamento
- transferir atendente
- encerrar e reabrir conversa

### 4. Fluxos especializados

Objetivo: cobrir modulos especificos.

Passos principais:

- atendimento interno
- chamados e tickets
- inventario
- cobranca PIX
- comprovante de pagamento
- anexos e historico

### 5. Monitoramento e qualidade

Objetivo: apoiar operacao e gestao.

Passos principais:

- visualizar notificacoes
- acompanhar SLA
- consultar relatorios
- revisar metricas do servidor
- operar solicitacoes LGPD

## Estrutura recomendada do tutorial

### Camada 1. Tour global

Uso:

- primeiro acesso
- apresentar menu lateral
- explicar modulos principais
- orientar primeiros passos

Escopo:

- curto
- institucional
- sem entrar em detalhes profundos de cada modulo

### Camada 2. Tutoriais contextuais por tela

Uso:

- dentro da tela atual
- guiando os elementos reais da interface

Exemplos:

- tutorial da tela de instancias WhatsApp
- tutorial da tela de departamentos
- tutorial da central WhatsApp

### Camada 3. Checklists por objetivo

Uso:

- orientar implantacao e operacao

Exemplos:

- colocar a operacao no ar
- ativar atendimento interno
- ativar cobranca PIX
- treinar um novo atendente

### Camada 4. Ajuda persistente

Uso:

- microajuda em campos e acoes criticas

Exemplos:

- tooltip em campos sensiveis
- link "ver como configurar"
- acao "reiniciar tutorial desta tela"

## Proposta tecnica

### Persistencia

Criar tabelas para suportar tutoriais reutilizaveis.

#### tutorials

Campos sugeridos:

- id
- key
- name
- module
- audience
- is_active
- metadata
- created_at
- updated_at

#### tutorial_steps

Campos sugeridos:

- id
- tutorial_id
- step_key
- title
- body
- route_name
- selector
- placement
- expected_action
- is_optional
- step_order
- metadata
- created_at
- updated_at

#### user_tutorial_progress

Campos sugeridos:

- id
- user_id
- tutorial_id
- current_step_id
- status
- completed_at
- dismissed_at
- last_seen_at
- metadata
- created_at
- updated_at

## Regras de comportamento

- Se o usuario nao tiver permissao para uma area, o tutorial nao deve exibir passos daquela area.
- Se o seletor de um passo nao existir na tela, o sistema deve pular o passo com log de diagnostico opcional.
- Se o usuario concluir manualmente a acao esperada, o tutorial pode avancar automaticamente.
- O usuario deve poder fechar o tutorial sem perder o contexto da tela.
- O tutorial deve suportar retomada no ultimo passo.

## Prioridade de modulos para V1

### Fase 1. Infraestrutura base

- backend de cadastro dos tutoriais
- backend de progresso do usuario
- componente frontend de overlay, destaque e popover
- servico para resolver passos por rota e permissao

### Fase 2. Conteudo minimo inicial

- tour global da plataforma
- tutorial de instancias WhatsApp
- tutorial de departamentos
- tutorial da central WhatsApp

### Fase 3. Conteudo operacional adicional

- tutorial de chamados
- tutorial de inventario
- tutorial de cobranca PIX
- tutorial de relatorios e SLA

### Fase 4. Conteudo avancado

- tutorial de atendimento interno
- tutorial de LGPD
- tutorial de metricas do servidor

## Mapa de tutorial por tela

### Instancias WhatsApp

Pontos de destaque:

- provider
- instance key
- base URL
- API key
- campos da Cloud API
- webhook URL
- automacoes
- atendimento interno
- IA
- e-mail
- botoes de teste

### Departamentos

Pontos de destaque:

- nome e slug
- hierarquia
- e-mail
- publico e interno
- ticket department
- visibilidade do atendente
- cobranca habilitada
- provider
- modal de configuracao
- valor padrao
- descricao
- mensagem inicial
- produtos
- variaveis
- SLA

### Central WhatsApp

Pontos de destaque:

- filtros
- nova conversa
- lista de atendimentos
- abertura do atendimento
- assumir atendimento
- resposta
- templates
- anexos
- transferencias
- encerramento
- gerar PIX

### Chamados

Pontos de destaque:

- abrir chamado
- visualizar detalhes
- alterar status
- consumir inventario

### Relatorios e SLA

Pontos de destaque:

- cards principais
- filtros
- leitura do SLA
- indicadores de risco

## Estrategia de UX

- Usar um overlay leve com destaque por seletor.
- Evitar tutoriais longos demais em uma unica sessao.
- Sempre mostrar quantos passos faltam.
- Permitir "proximo", "voltar", "pular" e "concluir depois".
- Incluir CTA para "abrir checklist completo".

## Dependencias de implementacao

- migrations para tutoriais e progresso
- service para resolver passos ativos
- endpoints para iniciar, avancar, retroceder, concluir e reiniciar
- componente frontend de tutorial
- integracao com layout principal
- integracao por rota e por permissao

## Riscos

- passos quebrarem com mudanca de seletor no frontend
- excesso de tutorial gerar fadiga
- conflitos com modais existentes
- diferencas de permissao entre perfis

## Mitigacoes

- centralizar seletores de tutorial
- tratar passos como dados configuraveis
- pular passos indisponiveis com seguranca
- adicionar testes de regressao de renderizacao basica por rota

## Ordem recomendada de desenvolvimento

1. Modelagem de dados do tutorial
2. Motor backend de progresso
3. Componente frontend generico
4. Tour global
5. Tutorial de instancias WhatsApp
6. Tutorial de departamentos
7. Tutorial da central WhatsApp
8. Tutoriais operacionais adicionais

## Definicao de pronto para V1

Uma V1 pode ser considerada pronta quando existir:

- um tour global funcional
- progresso persistido por usuario
- retomada do tutorial
- tutoriais contextuais nas telas de instancias, departamentos e central WhatsApp
- permissao respeitada por perfil
- opcao de reiniciar tutorial

## Proximo passo recomendado

Implementar a infraestrutura base do tutorial, iniciando por:

- migrations
- modelos
- servico de progresso
- componente frontend global

Depois disso, popular com os tres primeiros tutoriais:

- plataforma geral
- instancias WhatsApp
- departamentos
