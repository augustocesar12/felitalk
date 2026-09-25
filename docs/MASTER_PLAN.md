# MASTER PLAN — Ecossistema Felício Soluções Integradas

Este documento é a especificação arquitetural de referência para a evolução dos sistemas:

* ERPRO
* FeliTalk
* FeliMeet
* ConstruApp

Ele deve ser consultado antes de alterações relevantes nesses projetos.

Este documento **não significa que todas as fases devem ser executadas de uma vez**.

A execução deve ocorrer incrementalmente, por fase, conforme solicitado.

O baseline operacional e o mecanismo de release do FeliTalk ficam em `docs/operations/production-baseline.md` e `deployment/deploy-release.sh`. A autoridade de licenças continua sendo o ERPRO; o deploy de um produto não deve modificar configurações ou dados de outro produto.

Em 24/09/2026, o FeliTalk passou a servir `current/public`, com releases versionadas por SHA e `.env`/storage em `shared/`. O scheduler único é cron `schedule:run`; Supervisor mantém os workers. O onboarding do tenant atual foi concluído pelo diagnóstico e serviço existentes. A mensagem outbound incerta permanece em investigação e o smoke real Evolution ainda deve ser comprovado antes da declaração de produção pronta.

---

# 1. PRINCÍPIOS GERAIS

Antes de criar qualquer funcionalidade nova:

1. analisar o código existente;
2. analisar migrations;
3. analisar services;
4. analisar APIs;
5. analisar jobs e queues;
6. analisar histórico Git;
7. procurar implementações removidas;
8. procurar código parcialmente implementado;
9. reaproveitar antes de recriar;
10. refatorar antes de substituir.

Princípio obrigatório:

> REAPROVEITAR → RECUPERAR → REFATORAR → SOMENTE ENTÃO CRIAR.

Evitar arquiteturas paralelas para funcionalidades que já existem.

Preservar compatibilidade sempre que possível.

---

# 2. PAPEL DE CADA PRODUTO

## ERPRO

O ERPRO é a autoridade central para:

* clientes;
* produtos;
* planos;
* contratos;
* licenças;
* assinaturas;
* entitlements;
* liberações;
* gestão comercial;
* controle administrativo dos produtos.

O ERPRO não deve assumir responsabilidades operacionais internas do FeliTalk ou FeliMeet.

---

## FeliTalk

O FeliTalk é uma aplicação SaaS multi-tenant responsável por:

* atendimento;
* contatos;
* conversas;
* mensagens;
* departamentos;
* canais;
* Meta WhatsApp Business Platform;
* Evolution;
* usuários;
* permissões;
* onboarding;
* CRM de oportunidades;
* integração com automações;
* integração com FeliMeet.

---

## FeliMeet

O FeliMeet deve funcionar como produto independente, SaaS e API-first.

Responsabilidades:

* reuniões;
* participantes;
* lobby;
* sala de reunião;
* moderação;
* status;
* eventos;
* logs;
* API;
* webhooks;
* autenticação serviço-a-serviço;
* integração com provider de mídia.

FeliTalk será apenas um consumidor da API do FeliMeet.

---

## ConstruApp

O ConstruApp deve ser utilizado como referência para o modelo atual de licenciamento por instalação dedicada.

Não transformar ConstruApp em SaaS.

Preservar seu funcionamento.

---

# 3. LICENCIAMENTO DO ERPRO

O ERPRO já possui mecanismos de licenciamento.

Esses mecanismos devem ser evoluídos, e não substituídos.

Devem existir formalmente dois modelos de implantação.

---

# 3.1 INSTALAÇÃO DEDICADA

Exemplo principal:

ConstruApp.

Modelo:

```text
Cliente A
↓
Instalação A

Cliente B
↓
Instalação B
```

Cada instalação pode possuir:

* domínio próprio;
* URL própria;
* banco próprio;
* ambiente próprio;
* configuration própria;
* installation ID;
* licença própria.

O mecanismo existente utilizado pelo ConstruApp deve ser preservado.

---

# 3.2 SAAS MULTI-TENANT

Exemplos:

* FeliTalk
* FeliMeet

Modelo:

```text
Uma aplicação
│
├── Tenant A
├── Tenant B
├── Tenant C
└── Tenant D
```

Não criar uma instalação independente para cada tenant.

O licenciamento deve representar conceitualmente:

```text
Produto
+
Cliente/Organização
+
Tenant
+
Licença/Assinatura
+
Plano
+
Entitlements
```

Caso não exista estrutura equivalente no ERPRO, considerar uma propriedade equivalente a:

```text
deployment_type
```

com valores conceituais:

```text
dedicated_installation
saas_multitenant
```

Os nomes finais devem respeitar a arquitetura existente.

---

# 4. ENTITLEMENTS

Aplicações SaaS não devem depender apenas do nome comercial do plano.

Evitar:

```php
if ($plan === 'premium')
```

Preferir autorização por feature/entitlement.

Exemplos do FeliTalk:

```text
whatsapp_meta
evolution
automation
ai
felimeet
api
max_users
max_channels
```

Exemplos do FeliMeet:

```text
meetings
waiting_room
max_participants
recording
moderation
api
webhooks
```

Antes de criar estrutura nova, procurar mecanismo equivalente no ERPRO.

---

# 5. INTEGRAÇÃO ERPRO ↔ FELITALK

O FeliTalk é SaaS multi-tenant.

Cada tenant deve possuir vínculo com seu registro correspondente no ERPRO.

O FeliTalk deve conhecer localmente:

* referência do cliente/organização no ERPRO;
* referência do produto;
* licença ou assinatura;
* plano;
* status;
* entitlements;
* limites;
* última sincronização;
* última validação válida.

Não consultar o ERPRO em toda requisição HTTP.

Implementar estratégia resiliente utilizando, quando apropriado:

* cache;
* sincronização;
* webhooks;
* atualização periódica;
* grace period;
* última validação válida.

Uma indisponibilidade curta do ERPRO não deve interromper imediatamente os atendimentos.

Suspensões reais devem ser propagadas de forma controlada.

Registrar logs de sincronização.

---

# 6. ONBOARDING DO FELITALK

O onboarding é parte essencial do produto.

Objetivo:

```text
ERPRO
↓
Produto liberado
↓
Licença sincronizada
↓
Tenant autorizado
↓
Onboarding
↓
Configurações iniciais
↓
Validação
↓
FeliTalk operacional
```

O FeliTalk já possui partes relacionadas ao onboarding.

Antes de implementar:

* procurar controllers;
* services;
* rotas;
* models;
* migrations;
* views;
* components;
* JavaScript;
* jobs;
* histórico Git.

Investigar especialmente mecanismos equivalentes a:

```text
/onboarding/*
onboarding/whatsapp/connect
onboarding/whatsapp/status
```

Também analisar:

* Meta Embedded Signup;
* Configuration ID;
* configuração Meta existente.

Não criar um onboarding paralelo.

---

# 6.1 CARACTERÍSTICAS DO ONBOARDING

Deve ser:

* tenant-aware;
* persistente;
* retomável;
* idempotente;
* auditável;
* resiliente.

Não armazenar todo o estado apenas em:

* session;
* browser;
* localStorage.

Persistir no backend.

Estados conceituais:

```text
not_started
in_progress
completed
blocked
error
```

Registrar também:

```text
current_step
started_at
completed_at
last_activity_at
last_error
metadata
```

Adaptar nomes à arquitetura existente.

---

# 6.2 PRÉ-REQUISITOS

O onboarding só pode prosseguir se houver:

* tenant válido;
* associação com ERPRO;
* licença ativa ou condição permitida;
* entitlement necessário.

---

# 6.3 ETAPAS DO ONBOARDING

## Etapa 1 — Organização

Validar:

* empresa;
* identificação;
* produto;
* plano;
* status;
* recursos contratados.

Não duplicar dados que já pertencem ao ERPRO.

---

## Etapa 2 — Dados do tenant

Permitir completar apenas informações específicas do FeliTalk.

Quando o ERPRO for a fonte de verdade, manter o ERPRO como autoridade.

---

## Etapa 3 — Canal

Mostrar somente providers habilitados pelos entitlements.

Exemplos:

```text
Meta WhatsApp Business Platform
Evolution
```

---

# 6.4 META WHATSAPP

Priorizar Embedded Signup.

Reaproveitar implementação já existente.

Fluxo esperado:

```text
Administrador
↓
Embedded Signup
↓
Meta
↓
Business/WABA
↓
Número
↓
Permissões
↓
Retorno
↓
FeliTalk
↓
Validação
↓
Canal conectado
```

Implementar ou preservar:

* Configuration ID;
* identificação de Business;
* identificação de WABA;
* identificação do número;
* validação da conexão;
* persistência;
* webhook;
* status.

Nunca expor no frontend:

* App Secret;
* tokens administrativos;
* secrets internos.

---

# 6.5 ESTADOS DO CANAL

Não utilizar somente:

```text
connected = true/false
```

Utilizar estados equivalentes a:

```text
not_configured
connecting
connected
attention_required
error
disabled
```

Exibir diagnóstico adequado.

---

# 6.6 RETOMADA

O usuário deve poder interromper o onboarding e retornar depois.

Exemplo:

```text
Embedded Signup iniciado
↓
usuário fecha navegador
↓
volta posteriormente
↓
FeliTalk consulta estado real
↓
continua do ponto correto
```

Não duplicar:

* WABA;
* números;
* configurações;
* registros.

---

# 6.7 EVOLUTION

Se habilitado pelos entitlements:

* reutilizar integração existente;
* reutilizar mecanismo de conexão;
* validar instância;
* registrar status.

Meta e Evolution devem ser tratados como providers diferentes do mesmo conceito de canal.

---

# 6.8 DEPARTAMENTOS

O FeliTalk já possui departamentos e configuração de exibição no menu inicial.

Não criar greeting/menu estático paralelo.

O menu deve continuar sendo montado dinamicamente.

O onboarding deve apenas orientar:

* criação;
* edição;
* nome;
* descrição;
* visibilidade;
* ordem;
* regras já existentes.

---

# 6.9 USUÁRIOS

Orientar configuração inicial de:

* usuários;
* perfis;
* departamentos;
* responsáveis;
* permissões.

Reutilizar RBAC existente.

Não criar outro mecanismo de permissões.

---

# 6.10 REGRAS OPERACIONAIS

Quando já suportado:

* horários;
* filas;
* distribuição;
* responsáveis;
* comportamento fora de horário.

Não criar motor avançado de automação dentro do onboarding.

Automação avançada pertence ao n8n.

---

# 6.11 FELIMEET NO ONBOARDING

Se entitlement estiver habilitado:

mostrar status do FeliMeet.

Estados conceituais:

```text
Disponível
Não contratado
Configuração pendente
```

Não bloquear todo o onboarding por configuração avançada do FeliMeet.

---

# 6.12 DIAGNÓSTICO FINAL

Antes de concluir verificar:

```text
Licença
Tenant
Canal
Provider
Webhook
Departamentos
Administrador
Permissões
```

Não enviar mensagens reais para clientes sem ação explícita.

---

# 6.13 CHECKLIST FINAL

Exemplo:

```text
Licença ............ OK
Organização ........ OK
WhatsApp ........... OK
Webhook ............ OK
Departamentos ...... OK
Usuários ........... OK
FeliMeet ........... Disponível

FeliTalk pronto para uso
```

---

# 6.14 EVENTOS DO ONBOARDING

Registrar eventos equivalentes a:

```text
onboarding.started
onboarding.step_completed
onboarding.channel_started
onboarding.channel_connected
onboarding.channel_failed
onboarding.completed
```

Nunca incluir secrets nos payloads.

---

# 7. CRM DE OPORTUNIDADES

O CRM existente atualmente está precário e praticamente limitado à criação de pipelines.

O FeliTalk já teve uma implementação mais completa.

ANTES DE IMPLEMENTAR NOVO CRM:

INVESTIGAR O HISTÓRICO GIT.

Pesquisar:

```text
opportunity
opportunities
deal
deals
lead
crm
pipeline
stage
funil
oportunidade
negócio
```

Verificar:

* commits;
* branches;
* migrations;
* models;
* controllers;
* services;
* views;
* components;
* routes;
* APIs.

Recuperar o máximo possível.

Refatorar código antigo quando necessário.

Só recriar quando realmente não existir implementação reaproveitável.

---

# 7.1 PIPELINES

Cada organização pode ter pipelines próprios.

Campos mínimos:

```text
organization
name
description
status
order
configuration
```

---

# 7.2 ETAPAS

Cada pipeline possui etapas ordenáveis.

Exemplo:

```text
Novo contato
Qualificação
Proposta
Negociação
Fechado ganho
Fechado perdido
```

---

# 7.3 OPORTUNIDADES

Uma oportunidade deve poder conter:

```text
title
organization
pipeline
stage
responsible_user
contact
conversation
source
estimated_value
currency
expected_close_date
status
notes
tags
metadata
timestamps
```

Adaptar ao código existente.

---

# 7.4 CONVERSA → OPORTUNIDADE

Fluxo:

```text
WhatsApp
↓
Conversa
↓
Atendente
↓
Criar oportunidade
↓
Pipeline
↓
Etapa
```

A oportunidade deve manter referência à conversa quando aplicável.

---

# 7.5 HISTÓRICO

Registrar:

```text
opportunity.created
responsible.changed
stage.changed
value.changed
comment.created
conversation.linked
opportunity.won
opportunity.lost
opportunity.reopened
```

Reutilizar auditoria existente quando possível.

---

# 7.6 INTERFACE

Refinar CRM com:

* pipelines;
* Kanban;
* drag-and-drop;
* cards;
* filtros;
* busca;
* responsável;
* contato;
* valor;
* status;
* detalhes da oportunidade.

Manter padrão visual do FeliTalk.

---

# 8. FELIMEET — RECUPERAÇÃO DA VPS INTERSERVER

Existe implementação do FeliMeet na VPS da InterServer.

O código deve ser analisado seletivamente.

Inicialmente:

* somente leitura;
* não alterar infraestrutura;
* não reiniciar serviços;
* não executar mudanças destrutivas.

---

# 8.1 PODE SER RECUPERADO

Somente elementos pertencentes à aplicação/produto FeliMeet.

Exemplos:

* backend;
* controllers;
* models;
* services;
* repositories;
* DTOs;
* requests;
* resources;
* policies;
* routes;
* migrations da aplicação;
* frontend;
* JavaScript/TypeScript;
* CSS;
* assets;
* componentes;
* lobby;
* sala;
* reuniões;
* participantes;
* agendamento;
* moderação;
* tokenização na camada da aplicação;
* eventos;
* webhooks da aplicação;
* status;
* logs;
* administração.

Analisar cada arquivo antes de copiar.

---

# 8.2 NÃO PODE SER TRAZIDO

Não copiar:

* LiveKit Server;
* binários LiveKit;
* configuração LiveKit;
* WebRTC interno;
* TURN;
* STUN;
* Coturn;
* Egress;
* Ingress;
* Redis do motor;
* banco do motor;
* bancos de produção;
* backups;
* volumes;
* containers;
* Docker Compose da infraestrutura;
* certificados;
* private keys;
* secrets;
* `.env`;
* credenciais;
* senhas;
* tokens;
* firewall;
* configurações de rede;
* scripts de infraestrutura;
* dados persistidos.

Objetivo:

> recuperar o produto FeliMeet, não a infraestrutura do motor de mídia.

---

# 9. ARQUITETURA DO FELIMEET

Separação desejada:

```text
FeliMeet Application
        ↓
Domain / Services
        ↓
Meeting Provider
        ↓
LiveKit
```

LiveKit é o motor.

FeliMeet é o produto.

Evitar acoplamento direto de controllers e regras de negócio ao LiveKit.

Quando apropriado:

```text
MeetingProvider
```

Implementação atual:

```text
LiveKitMeetingProvider
```

Adaptar os nomes à stack existente.

---

# 10. FELIMEET API-FIRST

FeliMeet deve funcionar independentemente do FeliTalk.

Arquitetura:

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

Isso deve permitir futuramente:

* FeliMeet standalone;
* ERPRO + FeliMeet;
* outros sistemas;
* integrações externas.

---

# 11. API DO FELIMEET

Estruturar API versionada.

Conceitualmente:

```http
POST   /api/v1/meetings
GET    /api/v1/meetings
GET    /api/v1/meetings/{id}
PATCH  /api/v1/meetings/{id}
DELETE /api/v1/meetings/{id}

POST /api/v1/meetings/{id}/start
POST /api/v1/meetings/{id}/end
POST /api/v1/meetings/{id}/join-token

GET /api/v1/meetings/{id}/participants
GET /api/v1/meetings/{id}/events
GET /api/v1/meetings/{id}/logs
```

Antes de criar novos endpoints, verificar os já existentes.

---

# 12. EXTERNAL REFERENCES

O FeliMeet não deve conhecer internamente as tabelas do FeliTalk.

Permitir:

```text
source
external_id
metadata
```

Exemplo:

```json
{
  "source": "felitalk",
  "external_id": "conversation:458",
  "metadata": {
    "conversation_id": 458
  }
}
```

Não utilizar foreign key entre banco do FeliMeet e banco do FeliTalk.

---

# 13. AUTENTICAÇÃO DA API

Implementar ou reutilizar:

* API Keys;
* service-to-service auth;
* scopes;
* revogação;
* auditoria.

Scopes conceituais:

```text
meetings:read
meetings:create
meetings:update
meetings:manage
participants:read
participants:manage
logs:read
webhooks:manage
```

Nunca fornecer credenciais administrativas do LiveKit aos consumidores da API.

---

# 14. FRONT-END DO FELIMEET

O front deve oferecer experiência de sala de reunião profissional.

Referências funcionais:

* Microsoft Teams;
* Google Meet;
* Zoom.

Não copiar:

* código;
* layout;
* assets;
* identidade visual.

Criar identidade própria.

---

# 14.1 LOBBY

Deve possuir:

* nome;
* preview da câmera;
* câmera;
* microfone;
* saída de áudio quando suportada;
* ativar/desativar vídeo;
* ativar/desativar áudio;
* tratamento de permissões;
* mensagens de erro;
* botão entrar.

---

# 14.2 SALA

Conforme suporte técnico disponível:

* grid;
* speaker view;
* câmera;
* microfone;
* compartilhamento de tela;
* participantes;
* chat;
* levantar mão;
* informações;
* copiar convite;
* dispositivos;
* fullscreen;
* indicador de conexão;
* controles de moderador;
* sair;
* encerrar reunião.

Responsivo para:

* desktop;
* tablet;
* mobile.

---

# 15. GESTÃO DO FELIMEET

Painel administrativo com:

```text
Agendadas
Aguardando
Em andamento
Finalizadas
Canceladas
Falhas
```

Campos relevantes:

```text
title
organization
source
external_id
host
scheduled_at
started_at
ended_at
duration
participant_count
status
```

Estados conceituais:

```text
scheduled
waiting
active
ended
cancelled
failed
```

---

# 16. PARTICIPANTES

Persistir somente informações de domínio necessárias:

```text
identity
name
role
joined_at
left_at
duration
status
metadata
```

Não persistir informações WebRTC internas sem necessidade.

---

# 17. EVENTOS DO FELIMEET

Eventos de domínio:

```text
meeting.created
meeting.scheduled
meeting.started
meeting.ended
meeting.cancelled
meeting.failed

participant.joined
participant.left

screen_share.started
screen_share.ended
```

Evitar expor eventos internos irrelevantes do motor.

---

# 18. ACTIVITY LOG

Visão humana.

Exemplo:

```text
14:30 — reunião criada
14:31 — João entrou
14:32 — Maria entrou
14:40 — compartilhamento iniciado
15:02 — reunião encerrada
```

---

# 19. TECHNICAL LOG

Registrar de forma segura:

```text
event_id
event_type
meeting_id
organization_id
correlation_id
request_id
source
status
error
timestamps
payload sanitizado
```

Nunca armazenar secrets.

---

# 20. WEBHOOKS

FeliMeet deve permitir envio de eventos a consumidores.

Implementar:

* endpoint;
* eventos inscritos;
* secret;
* assinatura HMAC;
* attempts;
* retry;
* status;
* HTTP response;
* último erro;
* logs;
* idempotência.

---

# 21. INTEGRAÇÃO FELITALK ↔ FELIMEET

Fluxo:

```text
Conversa FeliTalk
↓
Atendente inicia reunião
↓
Verificação de entitlement
↓
FeliMeet API
↓
Reunião criada
↓
ID + URL retornados
↓
FeliTalk associa referência
↓
Cliente recebe convite
```

FeliTalk deve armazenar apenas referências necessárias.

Não replicar domínio interno do FeliMeet.

---

# 22. LICENCIAMENTO DO FELIMEET

Antes de permitir reunião:

verificar entitlement correspondente.

Não utilizar regras fixas baseadas exclusivamente no nome do plano.

---

# 23. HEALTH E STATUS

Separar:

## Aplicação

```text
API
Database
Queue
Cache
Webhooks
```

## Dependências

```text
Meeting Provider
LiveKit API
serviços necessários à reunião
```

Estados:

```text
operational
degraded
unavailable
```

Não expor credenciais ou detalhes sensíveis.

---

# 24. MULTI-TENANCY

FeliTalk e FeliMeet devem impedir acesso cross-tenant.

Auditar especialmente:

* route model binding;
* queries;
* policies;
* jobs;
* APIs;
* CRM;
* pipelines;
* opportunities;
* meetings;
* participants;
* API keys;
* webhooks;
* logs;
* exports;
* onboarding.

Nunca confiar apenas no ID enviado pelo cliente.

---

# 25. SEGURANÇA

Nunca:

* versionar `.env`;
* copiar credenciais;
* copiar secrets;
* copiar private keys;
* copiar bancos;
* copiar tokens;
* colocar App Secret no frontend;
* expor credenciais LiveKit;
* executar migrations destrutivas sem análise;
* misturar dados entre tenants.

Utilizar:

* autorização;
* policies;
* validação;
* transactions;
* encryption;
* secret management;
* logs sanitizados.

---

# 26. ORDEM DE EXECUÇÃO

Este é o roadmap de referência.

## Fase 0

Auditoria dos sistemas.

## Fase 1

Evolução do licenciamento ERPRO.

## Fase 2

Integração ERPRO ↔ FeliTalk.

## Fase 2.5

Provisionamento / Control Plane para ERPRO + FeliTalk SaaS: Application Registration global, identidade e credenciais criptografadas, bootstrap assinado assimetricamente, tenant provisioning idempotente, estado de provisioning separado da licença, outbox, queue, retry e observabilidade. O onboarding depende de aplicação registrada, tenant provisionado e licença ativa.

O provisioning automático de `dedicated_installation`, inclusive ConstruApp, será tratado em fase posterior. O contrato dedicated atual permanece compatível.

## Fase 3

Onboarding FeliTalk.

## Fase 4

Recuperação e evolução do CRM.

## Fase 5

Auditoria e recuperação seletiva FeliMeet.

## Fase 6

Arquitetura API-first FeliMeet.

## Fase 7

Front-end FeliMeet.

## Fase 8

Gestão de reuniões.

## Fase 9

Eventos, logs e webhooks.

## Fase 10

Integração FeliTalk ↔ FeliMeet.

## Fase 11

Health, observabilidade e refinamentos.

Executar somente as fases solicitadas em cada interação.

---

# 27. ESTRATÉGIA DE EXECUÇÃO

Para cada fase:

```text
ANALISAR
↓
IDENTIFICAR O QUE JÁ EXISTE
↓
CONSULTAR HISTÓRICO GIT
↓
REAPROVEITAR
↓
REFATORAR
↓
IMPLEMENTAR O QUE FALTA
↓
TESTAR
↓
REVISAR
↓
DOCUMENTAR
```

Não iniciar várias grandes refatorações simultaneamente.

---

# 28. TESTES PRIORITÁRIOS

Cobrir pelo menos:

## Licenciamento

* dedicated installation;
* ConstruApp existente;
* SaaS;
* tenant ativo;
* tenant suspenso;
* entitlement ativo;
* entitlement ausente;
* sincronização;
* indisponibilidade temporária ERPRO.

## Onboarding

* novo onboarding;
* retomada;
* licença inválida;
* tenant inválido;
* Meta;
* Embedded Signup;
* idempotência;
* Evolution;
* departamentos;
* conclusão;
* isolamento tenant.

## CRM

* pipeline;
* stages;
* opportunity;
* mudança de etapa;
* responsável;
* conversa associada;
* ganho;
* perda;
* isolamento tenant.

## FeliMeet

* criação;
* start;
* end;
* join token;
* participante;
* API key;
* scopes;
* webhook;
* HMAC;
* retry;
* idempotência;
* falha do provider;
* isolamento tenant.

---

# 29. DOCUMENTAÇÃO

Manter documentação atualizada.

## ERPRO

Documentar:

* tipos de implantação;
* licenciamento;
* entitlements;
* APIs;
* integração com produtos.

## FeliTalk

Documentar:

* integração ERPRO;
* onboarding;
* Meta;
* Evolution;
* CRM;
* FeliMeet.

## FeliMeet

Documentar:

* arquitetura;
* API;
* autenticação;
* provider;
* meetings;
* participants;
* events;
* logs;
* webhooks;
* integração.

---

# 30. RELATÓRIO AO FINAL DE CADA FASE

Informar objetivamente:

1. o que foi analisado;
2. o que já existia;
3. o que foi encontrado no Git;
4. o que foi reaproveitado;
5. o que foi recuperado;
6. o que foi refatorado;
7. o que foi criado;
8. migrations;
9. arquivos importantes alterados;
10. endpoints adicionados ou alterados;
11. testes executados;
12. resultados;
13. riscos;
14. pendências;
15. recomendações para a próxima fase.

---

# 31. REGRAS FINAIS

1. ERPRO é a autoridade de licenciamento.

2. ConstruApp continua sendo referência de instalação dedicada.

3. FeliTalk é SaaS multi-tenant.

4. FeliMeet é SaaS e API-first.

5. FeliTalk consome FeliMeet por API.

6. LiveKit é infraestrutura do motor, não o domínio de negócio do FeliMeet.

7. Não trazer infraestrutura LiveKit da VPS para o projeto FeliMeet.

8. Não recriar funcionalidades antes de analisar código e Git.

9. Onboarding deve ser retomável e idempotente.

10. CRM anterior deve ser procurado no Git antes de nova implementação.

11. Todos os módulos devem respeitar tenant isolation.

12. APIs devem possuir autorização adequada.

13. Secrets nunca devem ser versionados.

14. Grandes alterações devem ser divididas em fases.

15. Este documento é referência arquitetural, não autorização para executar todas as fases automaticamente.
