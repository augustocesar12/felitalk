# Estabilização operacional FeliTalk — 24/09/2026

Escopo: tenant Evolution em `atendimento.felitalk.com.br`. A release de aplicação publicada e verificada é `5736a9328f5e8bba61e78c43634deae4b9a0aa5d`. Este relatório separa código implementado de operação comprovada; um HTTP readiness verde não substitui o diagnóstico de mensagens.

## 1. Alterações realizadas

- Investigado o evento 11 e a mensagem 18. Resultado externo **desconhecido**; estado incerto preservado. Criado comando administrativo de conciliação com evidência e auditoria, sem envio automático.
- Removido `schedule:work` do Supervisor e instalado um cron `schedule:run` por minuto como `www`. Mantidos os workers.
- Aplicados entitlements no backend para transcrição, OCR e IA; preservados aliases comprovados do ERPRO.
- Publicado layout `current -> releases/<SHA>` com `.env` e `storage` compartilhados, troca atômica, lock, health gate e retorno do symlink anterior se o gate falhar.
- Ajustados Nginx/FastCGI do domínio, TLS 1.2/1.3, HTTP 301 para HTTPS e permissões do `.env`.
- Concluído onboarding pelo serviço existente após diagnóstico real aprovado.
- Corrigido o reenvio de e-mail do tenant sem instância de e-mail: usa o Brevo da plataforma configurado antes de recorrer ao mailer Laravel. O aviso da captura correspondia ao fallback anterior `MAIL_MAILER=log`.

## 2. Arquivos alterados

Código: `app/Services/Operations/UncertainMessageReconciler.php`, controllers e services de mensagens/IA, `app/Services/Mail/InstanceMailService.php`, `config/release.php`, `routes/event-engine.php`. Operação: `.github/workflows/main.yml`, scripts e perfis em `deployment/`, `.env.example`. Interface e ativos: páginas legais em `public/`. Documentos: `AGENTS.md`, `README.md`, `docs/MASTER_PLAN.md`, `docs/FELITALK_SAAS_ACTIVATION.md` e relatórios em `docs/operations/`. Testes: suites de mensagens, health, interface, transferências e e-mail. O diff completo está na branch `codex/operational-stabilization-20260924`.

## 3. Migrations

Nenhuma migration nova. Em produção, o deploy informou `Nothing to migrate`. Não houve rollback de schema, `migrate:fresh`, `db:wipe` ou atualização manual de licença/tenant.

## 4. Serviços e configuração operacional

- PHP-FPM, cron e filas operam como `www`; o usuário SSH `deploy_felitalk` publica releases e não lê o storage privado. `.env` é `0640`, proprietário `deploy_felitalk`, grupo `www`.
- Supervisor: filas `events`, `automations`, `default`, `payments` e `transcriptions` ativas; sem processo `schedule:work`. Cron único usa `current/artisan`; `schedule:list` inclui dispatch/health de mensagens, ERPRO sync, expiração, renovação e heartbeats.
- Nginx aponta para `current/public`. O FastCGI deste site usa `$realpath_root` para que PHP-FPM execute o SHA novo após troca do symlink. `nginx -t` passou.
- Meta Embedded Signup permanece implementado, sem instância ativa ou smoke real neste tenant: **não homologado**.
- Correção de e-mail: teste genérico pela API Brevo retornou ID e o painel Brevo registrou **Entregue**. A mensagem original de convite não foi reenviada automaticamente.

## 5. Resultado dos testes

Suite PHP completa após as alterações de código: **563 testes, 2.971 assertions, 0 failures, 0 skipped, 24,742 s**. Testes JavaScript: **8 pass, 0 fail, 0 skipped**. Pint nos PHP modificados, `bash -n` dos scripts e build Vite passaram. O job `test` do GitHub Actions no PR #1, run `36058204928`, concluiu com `success`; o job de deploy foi ignorado nesse evento de PR. Abrangência nova: conciliação, entitlement de transcrição, readiness/release, onboarding e fallback de e-mail. O restore foi testado separadamente em MySQL isolado.

## 6. Resultado do readiness

Em `5736a93`, `/health/ready` respondeu HTTP 200 com database, cache, storage, filas, workers e scheduler `ok`; `/health/release` e `deploy-revision.txt` publicaram o mesmo SHA. O gate CLI executado como `www` resultou `ready`. Executá-lo como `deploy_felitalk` resulta `storage: failed` por isolamento intencional de permissões e não deve ser usado como gate. `/health/live` e `/login` responderam 200 no ambiente restaurado.

## 7. Resultado do messaging health

**FAIL / attention_required**: 1 evento falho, 1 mensagem incerta, 1 `sending` antigo. Evento 11/mensagem 18 têm falha de conexão com a Evolution e não possuem ID externo. O provider não forneceu prova conclusiva de entrega nem de não envio. Não houve retry, skip, SQL manual ou reenvio. Ver `incident-2026-09-24-uncertain-message-18.md`.

## 8. Resultado do smoke Evolution

Conexão e configuração do canal verificadas por leitura e diagnóstico do onboarding. **Inbound e outbound reais: NOT VERIFIED**; falta número de teste seguro. Não usar cliente real nem a mensagem 18 como smoke.

## 9. Backup e restore

Snapshot MySQL, storage, `.env` e configuração criado fora do webroot, cifrado, com checksum. Restore em MySQL 8.4 isolado importou 94 tabelas, reconheceu 70 migrations `Ran`, 1 organização/2 usuários e 91 arquivos de storage; aplicação e login renderizaram HTTP 200. A instância MySQL temporária foi desligada após o teste. Detalhes em `restore-drill-2026-09-24.md`. **Pendente:** cópia externa automática com retenção, separação durável da chave e exercício cronometrado de RTO.

## 10. Deploy e rollback

Cutover para `releases/` concluído; `current` aponta para `5736a93`. O script de deploy instala dependências, aplica migrations compatíveis, otimiza, troca symlink atomicamente, reinicia filas, exige readiness e SHA HTTP/estático. Tentativas com gate falho restauraram `current` anterior; nenhuma migration foi revertida. Páginas públicas legais e endpoints de health respondem 200. Workflow GitHub Actions foi versionado para testes, build e deploy na `main`; o job de testes do PR #1 passou. O **deploy pelo GitHub não foi executado de ponta a ponta**: faltam secrets SSH no ambiente `Prod` e uma execução observada.

## 11. Pendências restantes

1. Conciliar evento 11/mensagem 18 com evidência externa conclusiva; manter a mensagem incerta até então.
2. Executar smoke Evolution inbound/outbound com número e tenant de teste, verificando webhook, ID externo, ordenação e status.
3. Configurar acesso SSH dedicado para GitHub Actions no ambiente `Prod`, executar e observar o pipeline antes de considerar CI/CD validado. A ampliação de acesso depende de confirmação do proprietário.
4. Implementar backup externo automático, retenção e teste cronometrado de RTO.
5. Confirmar alias `automation_advanced`/`automacao` no ERPRO antes de ativá-lo. Homologar Meta somente quando houver instância e fluxos reais.
6. Verificar persistência do onboarding também após logout/login; reload e backend foram verificados.

## 12. Critério de produção

| Requisito | Estado | Evidência |
| --- | --- | --- |
| Migrations | PASS | Deploy: `Nothing to migrate`; restore: 70 `Ran` |
| Database | PASS | HTTP readiness `ok`; restore MySQL isolado |
| Cache | PASS | HTTP readiness `ok` |
| Storage | PASS | HTTP readiness/CLI como `www` `ok`; restore de 91 arquivos |
| Licensing | PASS | Diagnóstico onboarding/ERPRO e testes de entitlements |
| Provisioning | PASS | Diagnóstico do tenant aprovado; onboarding concluído pelo serviço |
| RabbitMQ | PASS | Readiness da fila/event_queue `ok` |
| Workers | PASS | Heartbeats `ok`; Supervisor em execução |
| Scheduler único | PASS | Cron de `www`; `schedule:work` removido |
| HTTP readiness | PASS | `/health/ready` HTTP 200 na release `5736a93` |
| CLI readiness | PASS | `health:ready --json` como `www` resultou `ready` |
| Messaging health | **FAIL** | 1 evento falho, 1 mensagem incerta, 1 sending antigo |
| Evolution inbound | **NOT VERIFIED** | Sem número de teste seguro |
| Evolution outbound | **NOT VERIFIED** | Sem número de teste seguro; envio 18 não foi repetido |
| Backup | PASS | Snapshot cifrado e conferido; automação externa pendente |
| Restore | PASS | MySQL/storage/aplicação restaurados em isolamento |
| Deploy atômico | PASS | `current` por SHA e gates HTTP/SHA após publicação |
| Rollback | PASS | Retorno do symlink testado em falhas de gate; schema preservado |
| CI/CD GitHub | **NOT VERIFIED** | Workflow versionado, secrets SSH e run pendentes |
| SSL | PASS | TLS 1.2/1.3; TLS 1.1 recusado |
| HTTPS redirect | PASS | HTTP 301 para HTTPS |
| Domínio | PASS | Host oficial e páginas legais HTTP 200 |
| Onboarding | PASS | Diagnóstico real aprovado; status `completed` persistido e reload verificado |
| Entitlement enforcement | PASS | Backend e testes para transcrição, OCR e IA |
| Meta | **NOT VERIFIED** | Implementado, sem instância ativa neste tenant |

## 13. Conclusão

**NÃO PRONTO PARA PRODUÇÃO**

O site está disponível e a nova release responde ao readiness, mas o critério CORE de mensagens permanece em falha e o smoke Evolution real não foi comprovado. Não liberar novas funcionalidades nem declarar a operação homologada até conciliar a mensagem incerta e concluir o teste de ponta a ponta.
