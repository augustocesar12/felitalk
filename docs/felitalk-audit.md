# FeliTalk — Auditoria inicial

**Data:** 14/09/2026  
**Escopo:** Fase 0 — leitura estática do repositório, migrations, rotas, configuração, testes e build.  
**Premissa:** o FeliTalk é um produto novo sobre uma base legada temporária; o comportamento atual não é a arquitetura-alvo.

## Resumo executivo

O repositório já ultrapassou um protótipo: há atendimento WhatsApp multiempresa, departamentos, atribuição e transferência, anexos, templates, notificações, pagamentos, CRM inicial, integrações incorporadas, barramento durável de eventos, automações via webhook, RabbitMQ, Reverb e administração de plataforma. A base, porém, continua organizada em torno do produto escolar original e concentra regras de vários domínios nas mesmas entidades e serviços.

Os ativos de maior valor são o isolamento explícito por `organization_id`, a persistência de eventos, a idempotência de mensagens/comandos, os controles de webhook, a camada de permissões de conversa, as migrations incrementais e a suíte de 373 testes. Os principais bloqueios para a visão FeliTalk são:

1. ausência de interfaces canônicas para mensageria, pagamentos e IA;
2. `Conversation` acumulando atendimento, solicitação interna, ticket, venda e automação em `metadata`;
3. serviços e controllers excessivamente grandes;
4. multi-tenancy aplicado manualmente, sem uma fronteira central obrigatória;
5. CRM escolar e pipeline fixo, sem entidades `Pipeline` e `Stage`;
6. inexistência de LiveKit/videochamada, motor de regras, identidade omnichannel e knowledge base;
7. dois caminhos de processamento de mensagens, conforme o event engine esteja ligado ou desligado;
8. suíte parcialmente quebrada por divergência do diretório de build Vite.

## Evidências e inventário

| Item | Evidência observada |
| --- | --- |
| Runtime | PHP exigido `^8.3`; Laravel `13.31.0`; ambiente Laragon com PHP 8.3.30 disponível |
| Front-end | Blade, CSS próprio, Bootstrap/DataTables/Select2 via layout, Vite 8 e Tailwind 4 |
| Persistência | MySQL configurado no `.env`; SQLite em memória nos testes; 60 migrations |
| Aplicação | 52 models, 44 controllers, 57 services, 7 jobs, 1 evento broadcast e 2 observers |
| HTTP | 212 rotas: 88 GET/HEAD, 87 POST, 25 PUT, 7 DELETE, 4 PATCH e 1 rota mista |
| Assíncrono | Laravel Queue; RabbitMQ disponível; Reverb para broadcasting; cache lock para ordenação |
| Testes | 373 testes executados, 330 aprovados e 43 falhos em 123 s |
| Build | `npm run build` aprovado; artefatos gerados em `public/build` |
| Banco local | MySQL não estava acessível em `127.0.0.1:3306`; schema auditado pelas migrations |

O executável `php` padrão do terminal é 8.2.12 e não atende ao projeto. Os comandos Laravel só funcionaram usando explicitamente `C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`. Isso é um risco de onboarding e CI local.

## Funcionalidades existentes

| Funcionalidade | Estado | Avaliação |
| --- | --- | --- |
| Autenticação, cadastro, verificação e reset | completa | KEEP/REFACTOR: fluxo funcional; consolidar políticas e linguagem do produto |
| Organizações/empresas | completa | KEEP: entidade central, domínio e administração de plataforma existentes |
| Multi-tenant | parcial | REFACTOR crítico: ampla presença de `organization_id`, porém escopo manual |
| Roles e autorização | parcial | REFACTOR: roles fixas e `ConversationPermissionService`; falta RBAC por permissão |
| Departamentos, hierarquia e horários | completa | KEEP/REFACTOR: útil, mas carrega configurações escolares e de pagamento |
| Atendimento/conversas | completa-legado | REPLACE progressivo: funcional, mas concentra ticket, atendimento e venda |
| Mensagens WhatsApp | completa | REFACTOR crítico: Meta e Evolution suportados, ainda sem interface canônica |
| Contatos | parcial-legado | REPLACE: telefone único por tenant; sem `ContactIdentity`, múltiplos telefones ou campos formais |
| Anexos e arquivos | completa | KEEP/REFACTOR: captura, OCR e transcrição; revisar storage tenant e filas |
| Templates e respostas rápidas | completa | KEEP/REFACTOR: bom ativo, precisa alinhamento omnichannel |
| Notificações | completa | KEEP: portal, e-mail e polling; evoluir observabilidade e realtime |
| Realtime | parcial | KEEP/REFACTOR: Reverb e canais tenant-aware; build está inconsistente |
| Event bus | parcial-moderna | KEEP/REFACTOR: `domain_events`, deduplicação e workers; expandir catálogo/contratos |
| Webhooks/n8n | parcial-moderna | KEEP/REFACTOR: HMAC, endpoint policy, entregas e alertas; n8n não é entidade explícita |
| Motor de regras | inexistente | NEW |
| CRM/oportunidades | experimental | REPLACE progressivo: uma tabela e estágios fixos de matrícula |
| Pipelines configuráveis | inexistente | NEW |
| Pagamentos | parcial-avançada | REFACTOR: AbacatePay, Asaas e PagBank existem, porém sem `PaymentGateway` |
| Eventos/venda de mesas | completa-específica | REPLACE/REMOVE conforme estratégia comercial; forte origem vertical |
| IA | experimental | REFACTOR: OpenAI direto para resumo, vendas, OCR e transcrição; sem gateway/provider |
| Copiloto | inexistente | NEW |
| Base de conhecimento | inexistente | NEW |
| Videochamadas/LiveKit/TURN | inexistente | NEW; nenhuma classe, migration ou configuração encontrada |
| Grupos WhatsApp | inexistente | NEW; `conversation_type` não existe |
| Tickets, inventário e solicitações internas | legado útil/específico | ISOLAR; decidir produto/add-on antes de migrar |
| Privacidade/anonymização | parcial | KEEP/REFACTOR: requests e serviço de retenção existem; scheduler não está registrado |
| Auditoria | parcial | KEEP/REFACTOR: `PlatformAuditLog` cobre administração, não todo o domínio |
| Feature flags | parcial | REFACTOR: `PlanFeatureService` centraliza plano/licença/add-ons, mas não é feature manager geral |

## Arquitetura atual

### Entrada de mensagens

Há dois adapters HTTP distintos:

- `EvolutionGoWebhookController`, com segredo global, segredo por rota/instância e validações específicas;
- `WhatsAppCloudApiWebhookController`, que localiza a instância por `phone_number_id` e valida `X-Hub-Signature-256` quando existe app secret.

Ambos parseiam payloads específicos, verificam duplicidade, criam/atualizam contato, conversa e mensagem em transação e registram `message.received`. Com o event engine habilitado, `ProcessDomainEvent` chama `IncomingMessageProcessor`; desabilitado, o controller chama o processor diretamente. Esse dual path aumenta risco de divergência.

`IncomingMessageProcessor` encadeia, em ordem, atendimento interno, seleção de departamento, vendas de eventos, menu de vendas, pagamento, roteamento por palavra-chave, notificação e resposta automática. A ordem é regra de negócio implícita em código e funciona como um motor de regras não configurável.

### Saída de mensagens

`OutboundMessageSender` faz claim atômico `pending -> sending`, seleciona Meta ou Evolution por condicional, envia texto/anexo, persiste resultado e emite `message.sent` ou `message.failed`. Há tratamento conservador de resultado incerto e retry específico. O desenho é operacionalmente cuidadoso, mas a escolha de provider está espalhada por vários services.

### Atendimento, departamentos e filas

`ConversationController` (1.703 linhas) reúne listagem, filtros, visualização, atribuição, transferência, fechamento, reabertura, exclusão, stats e composição de tela. `ConversationPermissionService` implementa visibilidade e ações por role/hierarquia. A fila é representada por status, departamento e responsável na própria conversa; não existe entidade de queue, política de distribuição ou SLA timer independente.

Os status atuais (`waiting`, `open`, `analysis`, `paused`, `resolved`, `canceled`, `closed`, `pending_contact`, `pending_agent`, `transferred`) misturam atendimento, ticket e transição. Devem ser mapeados, não renomeados in-place.

### Contatos, conversas e timeline

Há separação física entre `contacts`, `conversations`, `conversation_messages` e `conversation_events`. Isso deve ser preservado. Entretanto:

- contato é único por `(organization_id, phone)`;
- identidades de canal ficam em `metadata.provider_jid`;
- assunto/contexto de venda, ticket e automação também ficam em JSON;
- `conversation_events` é a timeline operacional, enquanto `domain_events` é o outbox/barramento; os papéis são distintos, mas ainda não formalizados.

### Eventos, filas e webhooks

`DomainEventBus` persiste `domain_events` com UUID e chave de deduplicação, despachando após commit. `ProcessDomainEvent` serializa efeitos por conversa com cache lock, processa mensagens e cria `event_deliveries`. `DeliverDomainEvent` aplica HMAC, timestamp, timeout, bloqueio de redirects, política anti-SSRF, tentativas e telemetria. É a base moderna mais alinhada à arquitetura-alvo.

O `.env.example` recomenda RabbitMQ, mas o ambiente auditado está com `QUEUE_CONNECTION=sync` e cache em arquivo. Em produção, esse modo anula isolamento operacional e pode tornar webhook/IA/envio síncronos.

### Integrações

- **Evolution Go:** parsing, envio, mídia, provisioning e onboarding; forte acoplamento em services de domínio.
- **Meta Cloud API:** onboarding incorporado, validação, envio e mídia; também acessado diretamente.
- **PagBank, Asaas e AbacatePay:** integrações concretas e webhooks autenticados; seleção por `match` dentro de `PaymentFlowService`.
- **OpenAI:** chamadas HTTP diretas em quatro services; credenciais globais e por instância; não há `AIProviderInterface`.
- **Brevo:** canal de notificação/e-mail.
- **ERPRO licensing:** licença externa influencia features.
- **n8n:** atendido genericamente por automation webhooks; não mantém estado principal, o que está correto.
- **LiveKit/TURN:** ausentes.

### Front-end

Blade server-rendered concentra muito CSS/JS em arquivos grandes: `layouts/painel.blade.php` tem 884 linhas; `conversations/show.blade.php`, 838; configurações de WhatsApp e departamentos se aproximam de 900 linhas. A tela de atendimento possui lista, chat e sidebar de contato, mas ainda reflete o portal escolar, com alunos, responsáveis, turmas e linguagem ETEC. Há responsividade parcial no layout, porém poucos breakpoints específicos no workspace e forte dependência de modais/JS inline.

### Autenticação, autorização e segurança

Pontos positivos:

- CSRF padrão Laravel para web;
- throttling em login, onboarding e integrações;
- passwords hashed, secrets cifrados/ocultos em vários models;
- integration clients usam segredo hash, IP allowlist e rate limit;
- broadcasts verificam organização e permissão da conversa;
- webhooks de pagamento usam segredo/assinatura;
- automações bloqueiam redirect e aplicam política de endpoint;
- security headers globais.

Riscos:

- o middleware `tenant` apenas confirma que usuário e organização existem/estão ativos; não aplica escopo automático às queries;
- route model binding exige validação manual em cada action, deixando margem a IDOR em novas rotas;
- Cloud API aceita webhook quando nenhum app secret está configurado; configuração atual exige segredo na UI, mas registros antigos/incompletos permanecem risco fail-open;
- contatos, mensagens e anexos guardam dados pessoais e payloads brutos; é necessário classificar retenção, mascaramento e exportação;
- secrets em URL ainda existem em rotas de Evolution/PagBank por compatibilidade, ampliando exposição em logs/proxies;
- logs são inconsistentes e nem sempre incluem `request_id`, `organization_id` e correlação;
- `APP_DEBUG` está ligado no ambiente local exposto por URL ngrok; não é evidência de produção, mas exige barreira de deploy.

## Banco de dados

As migrations demonstram boa prática incremental e índices tenant-aware em tabelas centrais. Não foram alteradas migrations antigas. Pontos relevantes:

- `conversation_messages` cresce continuamente e possui índices por conversa/data, tenant/direção/status e tenant/instância;
- a unicidade de mensagem externa foi ajustada por migration posterior, evidenciando evolução de idempotência;
- `domain_events.deduplication_key` e `integration_commands` têm unicidade;
- várias configurações e estados complexos estão em JSON (`settings`, `metadata`, `payload`), dificultando constraints, busca e migração;
- `crm_opportunities.stage` é string fixa e não referencia pipeline/stage;
- `contacts.phone` é a identidade primária implícita;
- não há tabelas de rules, contact identities, conversation contexts/topics, video, knowledge base ou pipelines.

A conexão MySQL local estava indisponível, portanto não foi possível comparar schema aplicado, volumes reais, cardinalidade, plano de execução ou migrations pendentes. Essas verificações são pré-condição antes de qualquer backfill/cutover.

## Legado identificado

### LEGADO ÚTIL

- Organization, Department, User e seus relacionamentos tenant-aware;
- separação Contact/Conversation/Message;
- anexos, templates, horários, SLA básico e timeline;
- privacy requests e anonimização;
- testes de comportamento de atendimento e integrações.

### LEGADO REFATORÁVEL

- central de atendimento e permissões;
- serviços de Meta/Evolution;
- pagamentos e notificações;
- telas Blade e design system;
- feature gating por plano/licença;
- relatórios e busca de contexto.

### LEGADO TEMPORÁRIO

- fluxo síncrono quando event engine está desligado;
- campos escolares em Contact/Department/Conversation;
- status compartilhados entre ticket e atendimento;
- secrets em URL;
- adapters específicos chamados diretamente por domínio.

### LEGADO OBSOLETO OU CANDIDATO A PRODUTO SEPARADO

- nomenclatura Portal Escolar/ETEC em README, telas, comandos e JS (`window.etecEmbedEnded`);
- Student, Classroom e relacionamentos escolares no núcleo;
- módulo de venda de mesas/eventos como parte do mesmo bounded context;
- inventário técnico e chamados escolares, caso não componham a oferta FeliTalk.

Remoção deve ocorrer somente após decisão comercial, inventário de consumidores e migração de dados.

## Pontos críticos priorizados

1. **P0 — build/runtime de conversa:** views usam `@vite(..., 'realtime-build')`, mas Vite gera `public/build`; 43 testes falham por manifest ausente.
2. **P0 — isolamento tenant:** ausência de escopo obrigatório torna cada query e binding uma fronteira de segurança manual.
3. **P0 — mensageria:** provider selection e parsing estão espalhados; falta DTO canônico e adapter contract.
4. **P0 — event engine:** dual path e `ProcessDomainEvent::$tries = 0` exigem política operacional clara; um evento anterior falho bloqueia os posteriores da conversa.
5. **P1 — acoplamento:** `PaymentFlowService` 2.075 linhas, `ConversationController` 1.703, `EvolutionGoService` 916 e múltiplos controllers/services acima de 700 linhas.
6. **P1 — domínio:** Conversation e Department são agregadores de configurações escolares, comerciais, ticket e pagamento.
7. **P1 — performance:** listagens e relatórios carregam coleções completas; CRM usa `get()` e agrupa em memória; busca administrativa duplica query paginada com uma query completa.
8. **P1 — RBAC:** roles fixas não correspondem ao catálogo de permissões futuro.
9. **P1 — IA:** integração direta e features específicas, sem gateway, orçamento, cache, política de dados ou telemetria uniforme.
10. **P2 — UI:** layout e páginas monolíticas, identidade antiga e responsividade não validada visualmente nesta execução.

## Validação

- `npm run build`: **aprovado** em 1,75 s.
- `artisan test`: **falhou** — 373 testes, 330 aprovados, 43 falhos, 1.968 assertions, 123 s.
- causa dominante observada: `ViteManifestNotFoundException` para `public/realtime-build/manifest.json`.
- `artisan migrate:status`: não executado com sucesso porque MySQL recusou conexão.
- auditoria visual em navegador: não realizada porque a aplicação/banco não estavam disponíveis; a análise de telas foi estática.

## Conclusão

O FeliTalk possui fundação reaproveitável, especialmente eventos, segurança de integrações, tenancy no schema e testes. A recomendação não é reescrever. O primeiro corte deve estabilizar runtime/testes e criar uma camada canônica de mensageria e tenant context à frente do legado. Só então migrar atendimento, contatos e status pelo Strangler Pattern. O mapa detalhado está em `felitalk-modernization-map.md` e a sequência executável em `felitalk-implementation-roadmap.md`.
