# FeliTalk — Relatório geral de desenvolvimento

**Data de referência:** 15/09/2026  
**Projeto:** FeliTalk / Portal Escolar — Central de Atendimento  
**Branch analisada:** `main`  
**Repositório:** `augustocesar12/felitalk`  
**Situação geral:** funcionalmente avançado, com suíte automatizada estável; ainda requer validações operacionais antes de ser considerado integralmente pronto para produção.

## 1. Resumo executivo

O FeliTalk evoluiu de uma central de atendimento WhatsApp para uma plataforma escolar e administrativa multiempresa. O sistema reúne atendimento externo e interno, gestão de contatos e alunos, chamados técnicos, inventário, oportunidades comerciais, pagamentos, eventos, automações, relatórios, administração da plataforma e integrações com provedores externos.

O núcleo funcional está implementado e protegido por uma suíte relevante de testes. Na validação mais recente foram executados **442 testes**, com **2.362 asserções**, sem falhas. O build de produção do front-end também foi concluído com sucesso.

A atualização das conversas foi simplificada nesta entrega. O navegador não depende mais de WebSocket, Laravel Echo, Pusher, Reverb ou de um worker `realtime` para manter a interface atualizada. A lista de atendimentos e o histórico da conversa agora utilizam **jQuery AJAX com polling incremental**, mantendo o banco de dados como fonte oficial dos dados.

Os principais pontos que ainda exigem atenção são validação com serviços externos reais, operação das filas assíncronas, backup e restauração, monitoramento, padronização do PHP 8.3 no servidor e testes de carga/concorrência.

## 2. Indicadores do repositório

| Indicador | Estado levantado |
| --- | ---: |
| Framework | Laravel 13.31.0 |
| PHP validado | 8.3.30 |
| Rotas registradas | aproximadamente 230 |
| Arquivos de migration | 63 |
| Arquivos de testes Feature | 39 |
| Arquivos de testes Unit | 5 |
| Resultado da suíte | 442 aprovados / 0 falhos |
| Asserções | 2.362 |
| Build front-end | aprovado com Vite 8.2.2 |
| Banco local analisado | MySQL |
| Fila local analisada | `sync` |

> A CLI padrão da máquina ainda aponta para PHP 8.2.12. A suíte foi executada explicitamente com PHP 8.3.30, versão compatível com as dependências atuais.

## 3. Arquitetura atual

### 3.1 Backend

- Laravel 13 com PHP 8.3 ou superior.
- Organização do domínio por controllers, models, services, observers, jobs, DTOs e adapters.
- Banco relacional MySQL em execução local, com suporte a SQLite para desenvolvimento e testes específicos.
- Isolamento multiempresa por `organization_id`, serviços de permissão e contexto de tenant.
- Sessões, cache, logs e filas configuráveis por ambiente.
- Webhooks autenticados para integrações de mensageria e pagamentos.

### 3.2 Front-end

- Views Blade renderizadas no servidor.
- Bootstrap 5, Bootstrap Icons, Select2, DataTables e SweetAlert.
- jQuery 3.7.1 para componentes existentes e para a nova sincronização AJAX.
- Vite para compilação dos assets do projeto.
- Layout responsivo para desktop e dispositivos móveis.
- Layout incorporável para abertura segura de conversas em sistemas externos.

### 3.3 Processamento assíncrono

O projeto possui suporte a RabbitMQ e jobs para eventos, automações, pagamentos, OCR, análise por IA, transcrições e novas tentativas de envio. Entretanto, o ambiente pode trabalhar com `QUEUE_CONNECTION=sync` quando a operação optar por executar essas tarefas durante a própria requisição.

Essa escolha tem uma troca clara:

- `sync`: dispensa worker permanente, mas aumenta o tempo das requisições e reduz a tolerância a falhas demoradas;
- RabbitMQ/workers: melhora isolamento e escalabilidade, mas exige processos supervisionados e monitoramento operacional.

## 4. Módulos desenvolvidos

### 4.1 Central de atendimento

- Caixa de entrada por organização e departamento.
- Filtros por atendente, não lidos, aguardando, abertos, encerrados e não atribuídos.
- Atribuição, transferência entre departamentos e transferência entre usuários.
- Encerramento, reabertura e exclusão lógica de conversas.
- Histórico de mensagens com paginação incremental.
- Envio de texto, anexos, contatos compartilhados e respostas rápidas.
- Acompanhamento dos estados de envio e opção de nova tentativa.
- Priorização, responsável atual, departamento e indicadores de SLA.
- Experiência responsiva e conversa em modo incorporado.

### 4.2 Integrações WhatsApp

- Evolution Go.
- Meta WhatsApp Cloud API.
- Recebimento de mensagens por webhook.
- Envio de mensagens e anexos.
- Tratamento de contatos compartilhados.
- Cadastro e onboarding de instâncias.
- Proteção dos webhooks por segredo e validações do provider.

As integrações estão cobertas por testes locais e mocks. Ainda é necessário manter testes de contrato e falha contra ambientes reais dos provedores.

### 4.3 Atendimento interno e chamados

- Solicitações internas separadas do atendimento externo.
- Chamados técnicos com estado, ambiente, local, equipamento e etiqueta.
- Notificações ao solicitante.
- Controle de acesso conforme organização, função e departamento.

### 4.4 Inventário

- Cadastro de itens de inventário.
- Movimentações e baixa de estoque.
- Associação de consumo e equipamentos a chamados técnicos.
- Histórico das movimentações.

### 4.5 CRM e oportunidades

- Pipelines e estágios comerciais.
- Oportunidades originadas por conversa.
- Histórico de atividades.
- Contexto da conversa disponível para o processo comercial.
- Estruturas novas de oportunidade coexistindo com compatibilidade legada.

### 4.6 Pagamentos e cobrança

- Fluxos para Asaas, PagBank e AbacatePay.
- Webhooks e atualização de estados de pagamento.
- Produtos de cobrança por departamento.
- Registro de pagamentos associados à conversa.
- Administração de planos, assinaturas e faturas da plataforma.

### 4.7 Eventos

- Cadastro e operação de eventos.
- Setores, mesas, carrinhos, itens e entregas.
- Bloqueio de mesa para reduzir conflito de venda simultânea.
- Integração do fluxo de venda com conversas e pagamentos.

### 4.8 Automações

- Regras e webhooks de automação.
- Motor de eventos duráveis.
- Registro de execução e tentativas de entrega.
- Integração preparada para ferramentas externas, como n8n.

O schema e os mecanismos principais existem, mas replay, DLQ, alertas de atraso e operação contínua ainda devem ser validados em produção.

### 4.9 IA, OCR e transcrição

- OCR de anexos.
- Análise de contexto comercial.
- Transcrição de áudio sob demanda.
- Registro de consumo de API.
- Filas separadas para operações demoradas.

Essas funções dependem de credenciais, limites, custos e disponibilidade de fornecedores externos. Devem permanecer desabilitadas quando não estiverem configuradas.

### 4.10 Administração e plataforma

- Administração de organizações, domínios, licenças e assinaturas.
- Configuração de departamentos, equipe, horários e permissões.
- Cadastro de contatos, alunos e responsáveis.
- Métricas do servidor e endpoints de saúde.
- Trilhas de auditoria e logs da plataforma.
- Ajuda contextual e acompanhamento de tutorial.
- Solicitações relacionadas à privacidade e retenção de dados.

## 5. Atualização automática via jQuery AJAX

### 5.1 Motivação

A solução anterior usava Laravel Reverb, Echo e Pusher como transporte principal, com polling apenas como contingência. Esse desenho exigia servidor WebSocket, proxy compatível, worker de broadcast, configuração de chaves e supervisão permanente dos processos. Como essa infraestrutura não estava operando de forma confiável no ambiente alvo, a atualização da tela se tornava instável.

### 5.2 Implementação atual

- Consulta AJAX incremental a cada 2 segundos enquanto a aba está visível.
- Uso dos endpoints existentes de sincronização e últimas mensagens.
- Atualização somente dos cards e mensagens alterados, sem recarregar a página.
- Bloqueio de requisições concorrentes para evitar corrida no navegador.
- Nova execução imediata quando uma mudança ocorre durante uma consulta ativa.
- Retentativa progressiva em falhas, limitada a 15 segundos.
- Suspensão do polling quando a aba fica oculta.
- Sincronização imediata ao voltar para a aba ou recuperar a conexão.
- Preservação da posição de leitura e indicador de novas mensagens.
- Atualização de não lidos, título da página, status, responsável e departamento.
- Suporte equivalente no painel principal e no layout incorporado.

### 5.3 Dependências removidas do front-end

- `laravel-echo`.
- `pusher-js`.
- Inicialização do cliente Echo.
- Obrigatoriedade de chave Reverb durante o build Vite.

O pacote PHP do Reverb permanece instalado por compatibilidade, mas não é necessário para o modo AJAX. O disparo de broadcast fica desabilitado por padrão através de `REALTIME_BROADCAST_ENABLED=false`.

### 5.4 Configuração recomendada

```env
BROADCAST_CONNECTION=null
REALTIME_BROADCAST_ENABLED=false
HEALTH_REALTIME_WORKER_REQUIRED=false
HEALTH_REVERB_REQUIRED=false
```

Após alterar o `.env`:

```bash
php artisan optimize:clear
php artisan config:cache
```

## 6. Supervisor e processos de produção

A atualização automática das conversas não precisa mais dos processos:

- `felitalk-reverb`;
- `felitalk-realtime`.

Esses dois processos podem ser parados e removidos depois da publicação e da aplicação das variáveis acima.

O Supervisor inteiro não deve ser desinstalado automaticamente caso os processos abaixo continuem ativos:

- `felitalk-events`;
- `felitalk-automation`;
- workers de pagamentos, mídia, OCR, IA ou transcrição eventualmente configurados.

Atualização da Fase 2.5: preservar `QUEUE_CONNECTION=rabbitmq`, event engine e workers
em produção. Não adotar `sync` como padrão produtivo nem retirar Supervisor apenas
pela troca do realtime. O perfil revisado está em `deployment/production-ajax.env.example`
e o roteiro em `docs/operations/phase25-homologacao.md`.

## 7. Segurança e isolamento

Controles existentes:

- Separação dos dados por organização.
- Verificação de permissão antes de exibir ou alterar conversas.
- Proteção contra acesso cruzado entre tenants coberta por testes.
- CSRF nas ações autenticadas.
- Segredos para webhooks.
- Validação de payloads de entrada.
- Exclusão lógica e preservação de histórico em operações sensíveis.
- Trilhas de auditoria para áreas administrativas.
- Política de hosts e origens configurável.

Pontos a continuar fortalecendo:

- tornar o contexto tenant obrigatório em todas as consultas e jobs legados;
- revisar permissões finas de todos os módulos administrativos;
- executar testes de segurança e autorização em staging;
- validar retenção, anonimização e recuperação de dados;
- rotacionar segredos e limitar origens no ambiente produtivo.

## 8. Qualidade e testes

### 8.1 Evidência da validação atual

```text
PHP utilizado: 8.3.30
Testes:        442 executados
Resultado:     442 aprovados, 0 falhos
Asserções:     2.362
Build Vite:    aprovado
Diff check:    aprovado
```

### 8.2 Cobertura funcional observada

- Central e interface de conversas.
- Sincronização incremental e permissões realtime/AJAX.
- Evolution Go e Meta Cloud API.
- Exclusão, transferência e atribuição de conversas.
- Configurações de organizações e departamentos.
- Chamados, inventário, pagamentos e eventos.
- Administração da plataforma e billing.
- Segurança multiempresa e anti-IDOR.
- Health checks e preparação de produção.
- Integração incorporada.
- SLA, relatórios e privacidade.

### 8.3 Limitações dos testes atuais

Os testes automatizados não substituem validações com:

- múltiplos operadores reais usando a mesma conversa;
- aparelhos móveis e navegadores diferentes;
- proxies, TLS e redes instáveis;
- volumes representativos de mensagens;
- indisponibilidade real dos provedores externos;
- restauração completa de backup;
- concorrência real no RabbitMQ e nos workers.

## 9. Estado por área

| Área | Estado | Observação |
| --- | --- | --- |
| Central de atendimento | funcional | pronta para homologação operacional |
| Atualização AJAX | implementada e testada | independente de Reverb/Supervisor realtime |
| Multiempresa e permissões | funcional, em endurecimento | ampliar fronteiras obrigatórias de tenant |
| Evolution Go | funcional, em endurecimento | validar contrato e falhas no ambiente real |
| Meta Cloud API | funcional, em endurecimento | validar credenciais, assinatura e limites reais |
| Chamados e inventário | funcional | requer homologação dos fluxos da equipe |
| CRM/oportunidades | em evolução | ainda existem estruturas de compatibilidade |
| Pagamentos | funcional, em endurecimento | reconciliação real e idempotência devem ser monitoradas |
| Eventos e vendas | funcional | testar concorrência e operação real |
| Automações/event engine | em evolução | operação assíncrona depende de workers |
| IA/OCR/transcrição | opcional | depende de credenciais, filas e controle de custos |
| Relatórios e SLA | funcional, em evolução | validar indicadores com dados produtivos |
| Backup e recuperação | pendente de exercício | definir e comprovar RPO/RTO |
| Deploy e observabilidade | em endurecimento | formalizar pipeline, rollback e alertas |

## 10. Riscos e pendências prioritárias

### Prioridade alta

1. Publicar a versão AJAX e validar duas ou mais sessões simultâneas.
2. Definir se o ambiente usará filas síncronas ou RabbitMQ com workers.
3. Não remover workers de eventos/automações sem decidir o impacto funcional.
4. Padronizar PHP 8.3 no CLI, cron, servidor web e processo de deploy.
5. Executar teste de backup e restauração em ambiente separado.
6. Validar webhooks e envios reais dos provedores WhatsApp.

### Prioridade média

1. Medir consumo do polling AJAX com o volume real de operadores.
2. Adicionar métricas de tempo de resposta e taxa de erro dos endpoints de sync.
3. Definir retenção para `conversation_changes`.
4. Completar alertas, DLQ e replay dos eventos assíncronos.
5. Padronizar locale da aplicação para `pt_BR` se for a decisão do produto.
6. Executar testes de carga, concorrência e dispositivos móveis.

## 11. Checklist de publicação desta entrega

1. Fazer backup do banco e do `.env` atual.
2. Publicar o código e instalar dependências.
3. Executar as migrations pendentes com `php artisan migrate --force`.
4. Executar `npm ci` e `npm run build` no processo de build.
5. Aplicar as variáveis do modo AJAX no `.env`.
6. Executar `php artisan optimize:clear` e `php artisan config:cache`.
7. Abrir duas sessões e confirmar recebimento, envio, transferência e não lidos.
8. Parar apenas `felitalk-reverb` e `felitalk-realtime`.
9. Confirmar que nenhuma fila `realtime` continua crescendo.
10. Validar health check, logs, webhooks e envio real.
11. Manter uma forma rápida de rollback do código, build, banco e configuração.

## 12. Critérios para considerar a versão pronta para produção

- Suíte automatizada verde no pipeline oficial.
- PHP 8.3 uniforme em todos os processos.
- Backup e restauração comprovados.
- Migrations aplicadas e verificadas.
- Teste com múltiplos atendentes e organizações.
- Teste de envio e recebimento com os provedores reais.
- Monitoramento dos endpoints AJAX e do banco.
- Decisão documentada sobre filas e Supervisor.
- Segredos, hosts e origens revisados.
- Procedimento de rollback testado.

## 13. Conclusão

O desenvolvimento atingiu um nível funcional consistente e possui uma base automatizada forte. A central de atendimento, os principais módulos escolares e administrativos e as integrações centrais já estão implementados. A substituição do WebSocket por jQuery AJAX reduz significativamente a complexidade operacional do realtime e elimina a dependência dos processos Reverb e `realtime`.

O próximo avanço deve priorizar homologação e operação, não apenas novas funcionalidades: publicação controlada, testes com provedores reais, decisão sobre workers, monitoramento, carga, backup e recuperação. Com esses gates concluídos, o sistema poderá avançar de “funcionalmente completo em várias áreas” para uma condição de produção comprovada e sustentável.
