# Ativação SaaS do FeliTalk

Este documento é a referência operacional da ativação ERPRO → FeliTalk. O endpoint técnico permanece no domínio canônico e o FeliTalk continua sendo uma única aplicação `saas_multitenant`.

## Configuração

No FeliTalk, configure uma única URL raiz por ambiente:

```env
ERPRO_LICENSING_URL=https://erpro.cloud
ERPRO_APP_SLUG=felitalk
ERPRO_PROVISIONING_PUBLIC_KEY_PATH=/caminho/erpro-provisioning-public.pem
```

O serviço acrescenta `/api/licensing/validate`; não coloque esse caminho na variável. `client_id` e `client_secret` vêm de `PlatformRegistration` e ficam criptografados. A chave pública valida o provisioning RSA. Nenhum secret deve aparecer em logs.

Workers necessários:

```bash
/www/server/php/83/bin/php artisan queue:work rabbitmq --queue=events --tries=1 --timeout=180
/www/server/php/83/bin/php artisan queue:work rabbitmq --queue=automations --tries=1 --timeout=180
/www/server/php/83/bin/php artisan queue:work rabbitmq --queue=default --tries=2 --timeout=180
# Os demais workers seguem a matriz em docs/operations/production-baseline.md.
# O unico acionador do scheduler em producao e o cron schedule:run a cada minuto.
```

## Fluxo e idempotência

`tenant.provision` localiza a organização por `erpro_customer_external_id`, preserva `licensing_external_id`, cria ou atualiza uma única `OrganizationLicense`, garante o administrador, domínio e onboarding, grava um snapshot inicial e agenda `ErproLicenseService::refresh()`. Reexecuções não duplicam organização, licença, usuário, domínio ou convite já enfileirado para o mesmo administrador.

O snapshot do payload libera o onboarding imediatamente; a validação S2S posterior reconcilia status, entitlements e limits com a autoridade do ERPRO. Falha de transporte preserva o último grant ainda vigente. Negação explícita bloqueia recursos.

## Dados institucionais e precedência

No primeiro provisionamento, o FeliTalk preenche `name`, `legal_name`, `document`, `email`, `phone` e `timezone` somente quando o ERPRO enviou valor não vazio. Em reprovisionamentos, um campo local já preenchido não é sobrescrito silenciosamente. O ERPRO é a fonte preferencial do preenchimento inicial; após a ativação, esses campos são editáveis localmente. Alterações remotas só completam campos locais vazios. O FeliTalk não possui coluna institucional própria para site, portanto o valor enviado não é duplicado em `settings`.

## Administrador e e-mails

O administrador é identificado pelo e-mail dentro da organização. Um e-mail já vinculado a outra organização rejeita o provisionamento. A senha inicial é aleatória e nunca é enviada; o convite contém token temporário do password broker. O job de e-mail possui retry e sua falha não desfaz tenant ou licença. Se e-mail institucional e e-mail do administrador forem iguais, somente o convite é enviado.

## Domínios

- `canonical`: usa `APP_URL` e não cria vínculo exclusivo.
- `managed_subdomain` ou `custom`: cria `OrganizationDomain` em `pending_verification`.
- Após TXT válido, o domínio passa para `pending_ssl`.
- O operador configura DNS/TLS na infraestrutura e confirma TLS para torná-lo `active`.

Somente hosts canônicos ou domínios `active` resolvem tenant. Hosts desconhecidos e domínios pendentes são rejeitados. Convites usam domínio personalizado apenas depois de ativo; provisioning, licensing, callbacks e webhooks continuam no domínio canônico. Não há automação com aaPanel nesta fase.

## Onboarding

O wizard salva diretamente nos models e services existentes: organização, Evolution/Meta, departamentos, equipe e configuração operacional. O diagnóstico final lê estado real e exige licença vigente, dados mínimos válidos, canal conectado, webhook, departamento ativo, administrador e configuração operacional salva. FeliMeet não contratado é informativo e não bloqueia.

Em 24/09/2026, o tenant de produção passou pelo diagnóstico real com todos os itens obrigatórios válidos. A finalização via `OnboardingManager::complete()` persistiu `completed`/`review` e gravou auditoria. Uma leitura nova confirmou o estado. A validação de navegação com logout/login real ainda depende de sessão de teste interativa.

## Homologação

1. No ERPRO, registre o app FeliTalk e confirme `registered`.
2. Crie/atualize a licença com administrador, domínio, plano e módulos.
3. Processe as filas nos dois sistemas.
4. Confirme `Organization`, uma `OrganizationLicense`, administrador e onboarding no FeliTalk.
5. Confirme convite sem senha e defina a senha pelo link temporário.
6. Conclua organização, WhatsApp inline, departamentos, equipe, configuração e diagnóstico.
7. Para domínio próprio, publique o TXT, verifique DNS, configure TLS e só então marque como ativo.

Rollback de aplicação deve preservar as migrations e os dados criados. Se o domínio falhar, mantenha-o pendente/inativo e use o domínio canônico. `erpro:bind-saas` permanece disponível apenas para recuperação administrativa.

## Limpeza temporária de tenants de teste

A exclusão definitiva fica desligada por padrão. Para uma janela controlada de testes, configure `PLATFORM_TENANT_DELETION_ENABLED=true`, limpe o cache de configuração e use **Plataforma → Empresas → Abrir empresa → Excluir tenant de teste**. A ação exige super admin, senha atual, nome exato da empresa e confirmação sobre recursos externos; usuários e dados locais são removidos em transação e a operação permanece no audit log.

Antes de excluir, cancele/revogue a licença no ERPRO e trate instâncias Evolution/Meta externas. Caso contrário, um novo evento do ERPRO pode reprovisionar o tenant. Ao terminar a limpeza, volte a variável para `false` e execute `php artisan config:cache`.
