# AGENTS.md — FeliTalk

Este repositório faz parte do ecossistema da Felício Soluções Integradas.

Antes de realizar alterações relevantes neste projeto, consulte o documento arquitetural mestre:

`docs/MASTER_PLAN.md`

O `MASTER_PLAN.md` contém a arquitetura-alvo, as responsabilidades entre sistemas, as restrições de integração e o roadmap de evolução.

Este arquivo define regras específicas para o FeliTalk.

---

# PAPEL DO FELITALK

O FeliTalk é uma aplicação SaaS multi-tenant responsável por:

* atendimento;
* contatos;
* conversas;
* mensagens;
* departamentos;
* usuários;
* permissões;
* canais;
* Meta WhatsApp Business Platform;
* Evolution;
* onboarding;
* CRM de oportunidades;
* integrações;
* automações;
* integração com FeliMeet.

O FeliTalk não deve assumir responsabilidades que pertencem ao ERPRO ou ao FeliMeet.

---

# ERPRO

O ERPRO é a autoridade central de:

* clientes;
* produtos;
* planos;
* contratos;
* licenças;
* assinaturas;
* entitlements;
* liberações comerciais.

O FeliTalk deve consumir e sincronizar essas informações.

Não implemente no FeliTalk um mecanismo paralelo de licenciamento.

O FeliTalk deve tratar seu modelo como:

`saas_multitenant`

ou equivalente definido pela arquitetura existente do ERPRO.

---

# LICENCIAMENTO

Antes de alterar qualquer lógica de licença:

1. consulte o `MASTER_PLAN.md`;
2. analise a integração atual com o ERPRO;
3. preserve compatibilidade;
4. não consulte o ERPRO em cada request;
5. utilize sincronização/cache/webhooks conforme arquitetura definida;
6. registre falhas e última validação válida;
7. respeite entitlements.

Evite regras rígidas baseadas apenas no nome do plano.

Não utilizar lógica semelhante a:

```php
if ($plan === 'premium')
```

quando existir ou puder ser utilizado um entitlement.

Preferir:

```text
feature → enabled/disabled
```

---

# MULTI-TENANCY

O FeliTalk é multi-tenant.

Toda implementação deve respeitar isolamento entre organizações.

Auditar especialmente:

* controllers;
* services;
* repositories;
* queries;
* policies;
* route model binding;
* jobs;
* queues;
* exports;
* APIs;
* webhooks;
* onboarding;
* CRM;
* pipelines;
* opportunities;
* conversations;
* messages;
* channels;
* API keys;
* logs.

Nunca confiar apenas em IDs recebidos pelo cliente.

Um tenant nunca pode consultar ou manipular dados pertencentes a outro tenant.

---

# ONBOARDING

O onboarding é uma parte prioritária do produto.

Antes de criar ou alterar onboarding, procure implementação existente.

Investigue especialmente:

* `/onboarding/*`;
* `onboarding/whatsapp/connect`;
* `onboarding/whatsapp/status`;
* controllers;
* services;
* models;
* migrations;
* views;
* components;
* JavaScript;
* jobs;
* histórico Git.

Não crie um onboarding paralelo.

O onboarding deve ser:

* persistente;
* retomável;
* idempotente;
* tenant-aware;
* auditável;
* resiliente.

Fluxo conceitual:

```text
ERPRO
↓
Licença liberada
↓
FeliTalk sincroniza licença
↓
Tenant autorizado
↓
Onboarding
↓
Configuração inicial
↓
Validação
↓
FeliTalk operacional
```

O estado do onboarding deve ser persistido no backend.

Não depender somente de:

* session;
* cookies;
* localStorage.

Estados conceituais:

```text
not_started
in_progress
completed
blocked
error
```

Adaptar os nomes à estrutura existente.

---

# META WHATSAPP

O FeliTalk já possui implementação relacionada à Meta.

Antes de criar qualquer nova integração, analisar profundamente a existente.

Priorizar Embedded Signup.

Investigar:

* Configuration ID;
* Business ID;
* WABA ID;
* Phone Number ID;
* Embedded Signup;
* webhooks;
* tokens;
* status;
* callbacks.

Reaproveitar o máximo possível.

Não expor:

* App Secret;
* access tokens administrativos;
* secrets;
* credenciais internas.

Secrets nunca devem ir para o frontend.

---

# ESTADOS DOS CANAIS

Não reduzir o estado de um canal apenas a:

```text
connected = true/false
```

Quando apropriado, suportar estados equivalentes a:

```text
not_configured
connecting
connected
attention_required
error
disabled
```

Os estados devem permitir diagnóstico administrativo.

---

# EVOLUTION

A integração Evolution existente deve ser reaproveitada.

Não recriar conexão ou provisioning sem antes analisar:

* serviços;
* APIs;
* webhooks;
* instances;
* jobs;
* migrations;
* histórico Git.

Meta e Evolution devem ser tratados como providers diferentes de um mesmo domínio de canais.

O restante do FeliTalk não deve depender desnecessariamente de detalhes específicos do provider.

---

# DEPARTAMENTOS E MENU

O FeliTalk já utiliza departamentos e suas configurações para montar o menu inicial.

Não implementar greeting/menu estático paralelo.

O menu inicial deve continuar sendo construído dinamicamente com base nos departamentos configurados.

O onboarding pode auxiliar o administrador a configurar:

* nome;
* descrição;
* visibilidade;
* ordem;
* regras existentes.

Mas não deve duplicar o mecanismo.

---

# AUTOMAÇÕES

O FeliTalk não deve se transformar em um construtor de automações.

Automações avançadas devem ser orquestradas pelo n8n.

Responsabilidade do FeliTalk:

* estado do negócio;
* dados;
* eventos;
* APIs;
* autorização;
* histórico.

Responsabilidade do n8n:

* orquestração;
* automações;
* integrações;
* regras avançadas;
* IA;
* workflows.

Evitar chamadas diretas ao n8n espalhadas pelo código.

Quando possível, utilizar uma camada central de eventos/integração.

---

# EVENTOS

Evoluir o sistema para eventos de domínio quando apropriado.

Exemplos:

```text
message.received
message.sent
message.delivered
message.read
message.failed

conversation.created
conversation.assigned
conversation.transferred
conversation.closed
conversation.reopened

contact.created
contact.updated

opportunity.created
opportunity.stage_changed

meeting.created
meeting.started
meeting.ended
```

Não criar eventos duplicados quando já existir implementação equivalente.

---

# CRM DE OPORTUNIDADES

O FeliTalk já teve uma implementação de CRM mais completa no passado.

Atualmente o módulo existente está limitado e os pipelines precisam de evolução.

ANTES DE CRIAR NOVA IMPLEMENTAÇÃO:

investigue o histórico Git.

Pesquisar por termos como:

```text
opportunity
opportunities
deal
deals
lead
leads
crm
pipeline
stage
funil
oportunidade
negócio
```

Investigar:

* commits;
* branches;
* migrations;
* models;
* controllers;
* services;
* views;
* components;
* APIs;
* rotas.

A ordem obrigatória é:

```text
RECUPERAR
↓
ADAPTAR
↓
REFATORAR
↓
CRIAR SOMENTE O QUE FALTA
```

---

# CRM — MODELO ESPERADO

O CRM deve possuir:

## Pipelines

* organização;
* nome;
* descrição;
* status;
* ordenação.

## Etapas

* pipeline;
* organização;
* nome;
* posição;
* tipo/status quando aplicável.

## Oportunidades

Uma oportunidade deve poder possuir:

* organização;
* pipeline;
* etapa;
* título;
* responsável;
* contato;
* conversa;
* origem;
* valor;
* moeda;
* previsão;
* status;
* observações;
* tags;
* metadata.

A estrutura final deve respeitar o código existente.

---

# CONVERSA → OPORTUNIDADE

O sistema deve permitir conceitualmente:

```text
Conversa
↓
Criar oportunidade
↓
Selecionar pipeline
↓
Selecionar etapa
↓
Associar responsável
```

A oportunidade deve poder manter referência à conversa de origem.

---

# HISTÓRICO DO CRM

Quando houver suporte, registrar eventos como:

```text
opportunity.created
opportunity.stage_changed
opportunity.owner_changed
opportunity.value_changed
opportunity.won
opportunity.lost
opportunity.reopened
```

Reutilizar o mecanismo de auditoria existente.

---

# FELIMEET

O FeliMeet é um produto separado.

Não implementar o domínio de reuniões diretamente dentro do FeliTalk.

Integração esperada:

```text
FeliTalk
↓
FeliMeet API
↓
FeliMeet
↓
Meeting Provider
↓
LiveKit
```

O FeliTalk deverá ser apenas um consumidor da API.

---

# CRIAÇÃO DE REUNIÃO

Fluxo conceitual:

```text
Conversa
↓
Atendente solicita reunião
↓
FeliTalk verifica entitlement
↓
FeliTalk chama FeliMeet API
↓
FeliMeet cria reunião
↓
Retorna ID e URL
↓
FeliTalk associa referência à conversa
```

O FeliTalk não deve replicar todo o domínio de reuniões.

Armazenar somente referências necessárias.

---

# LIVEKIT

LiveKit não pertence ao domínio do FeliTalk.

Não adicionar:

* configuração interna do LiveKit;
* credentials do LiveKit;
* TURN;
* STUN;
* Egress;
* Ingress;
* Redis;
* infraestrutura WebRTC;
* lógica interna de media server.

Essas responsabilidades pertencem ao FeliMeet e à infraestrutura.

---

# APIs

Antes de criar endpoints:

1. revisar APIs atuais;
2. evitar duplicação;
3. utilizar versionamento quando apropriado;
4. aplicar tenant isolation;
5. aplicar authorization;
6. adicionar validação;
7. adicionar testes.

Não permitir que integrações externas acessem diretamente o banco.

---

# SEGURANÇA

Nunca:

* versionar `.env`;
* versionar secrets;
* expor App Secret;
* expor tokens administrativos;
* copiar credenciais;
* salvar passwords em texto puro;
* confiar apenas em IDs fornecidos pelo frontend;
* permitir acesso cross-tenant.

Utilizar os mecanismos de segurança já presentes no projeto.

---

# LOGS

Logs devem ser úteis, mas seguros.

Registrar quando apropriado:

* organization;
* user;
* conversation;
* action;
* event;
* status;
* request/correlation ID;
* erro;
* timestamp.

Sanitizar:

* tokens;
* authorization headers;
* passwords;
* secrets;
* dados sensíveis desnecessários.

---

# MIGRATIONS

Antes de alterar banco:

* analisar schema existente;
* analisar migrations antigas;
* verificar dados em produção;
* preservar compatibilidade;
* evitar alterações destrutivas;
* criar índices quando necessário;
* verificar impacto multi-tenant.

Não remover colunas ou tabelas existentes sem análise explícita.

---

# HISTÓRICO GIT

O histórico Git é fonte de informação arquitetural.

Antes de reimplementar uma funcionalidade aparentemente ausente:

```bash
git log
git log --all
git branch -a
git grep
```

e comandos equivalentes podem ser usados para investigar versões anteriores.

Nunca assumir que código ausente atualmente nunca existiu.

---

# TESTES

Toda funcionalidade crítica deve possuir testes quando viável.

Prioridades:

* isolamento tenant;
* licença;
* entitlements;
* onboarding;
* Meta;
* Evolution;
* conversations;
* CRM;
* opportunities;
* APIs;
* integração FeliMeet;
* webhooks;
* idempotência.

Não considerar uma funcionalidade concluída apenas porque o happy path funciona.

---

# MASTER PLAN

Sempre consultar:

`docs/MASTER_PLAN.md`

antes de iniciar:

* mudanças arquiteturais;
* licenciamento;
* onboarding;
* CRM;
* integração ERPRO;
* integração FeliMeet;
* mudanças relevantes em Meta/Evolution.

O MASTER PLAN é a especificação arquitetural de referência.

Ele não é autorização para implementar todas as fases de uma vez.

Execute somente a tarefa/fase solicitada pelo usuário.

---

# PROCESSO DE TRABALHO

Para tarefas relevantes:

```text
1. ANALISAR
2. IDENTIFICAR IMPLEMENTAÇÃO EXISTENTE
3. CONSULTAR GIT QUANDO NECESSÁRIO
4. DEFINIR IMPACTO
5. REAPROVEITAR
6. IMPLEMENTAR
7. TESTAR
8. REVISAR
9. DOCUMENTAR
```

Evitar grandes alterações simultâneas em domínios diferentes.

---

# AO FINAL DE CADA TAREFA

Informar:

1. o que foi analisado;
2. o que já existia;
3. o que foi reaproveitado;
4. o que foi alterado;
5. o que foi criado;
6. migrations criadas;
7. endpoints alterados;
8. testes executados;
9. resultado dos testes;
10. riscos;
11. pendências;
12. recomendação para a próxima etapa.

---

# REGRAS FUNDAMENTAIS

1. FeliTalk é SaaS multi-tenant.

2. ERPRO é a autoridade de licenciamento.

3. Não criar mecanismo paralelo de licença.

4. Respeitar entitlements.

5. Onboarding deve ser persistente, retomável e idempotente.

6. Meta Embedded Signup existente deve ser reaproveitado.

7. Evolution existente deve ser reaproveitado.

8. Departamentos continuam sendo fonte do menu inicial.

9. O CRM antigo deve ser procurado no Git antes de ser reconstruído.

10. FeliMeet é sistema independente e deve ser consumido por API.

11. LiveKit não pertence ao domínio do FeliTalk.

12. n8n é responsável pelas automações avançadas.

13. Toda implementação deve respeitar tenant isolation.

14. Não versionar secrets.

15. Reaproveitar antes de recriar.

16. Consultar `docs/MASTER_PLAN.md` para decisões arquiteturais.

17. Não executar todas as fases do MASTER PLAN automaticamente.

18. Trabalhar incrementalmente e preservar compatibilidade.

## OPERAÇÃO DE RELEASE

Antes de publicar, consulte `docs/operations/production-baseline.md` e o último relatório de restore. O root de produção deve apontar para `current/public` após o bootstrap do layout `releases/` e `shared/`. Não publique por FTP na árvore ativa. Use o artefato do commit testado, mantenha `.env` e storage em `shared/`, execute um único cron `schedule:run` e faça rollback apenas do symlink de código. Migrations aplicadas não devem sofrer rollback automático. Não reenvie mensagens em `delivery_uncertain` durante ou após um deploy.

O bootstrap inicial para esse layout foi concluído em 24/09/2026. O script `deployment/bootstrap-cutover.sh` é de uso único; não o execute novamente. Novos deploys usam `deployment/deploy-release.sh`, após confirmar que o workflow GitHub tem credenciais SSH configuradas e uma execução real validada. A árvore mutável anterior foi preservada apenas para auditoria e retenção.
