# FeliTalk Serviços 1.9.3+30 - release candidata local

Data: 27/11/2026. A publicação controlada foi autorizada para a organização FeliTalk 6. Este documento registra os gates concluídos antes do merge e da ativação; nenhuma operação financeira real faz parte do escopo.

## Worktrees e baselines

| Projeto | Worktree | Branch | Baseline |
| --- | --- | --- | --- |
| FeliTalk | C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\felitalk-services-1.9.3 | codex/felitalk-services-1.9.3 | 755cb6e9fc45c2b90b054c17b95b1e7d2241232b |
| ERPRO | C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\erpro-felitalk-services-1.9.3 | codex/felitalk-services-1.9.3 | e76f7125f684402a3d4098d7d2fc437934c3c532 |
| Flutter | C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\felitalk-servicos-app-1.9.3 | codex/felitalk-services-1.9.3 | 7260cf0f958340d6bf4651f2ac19db298cf5e959 |

Os vendors de ERPRO e FeliTalk são cópias locais, não junctions. Os testes MySQL usaram somente s1_disposable, felitalk_g02b e felitalk_g04a3 na porta local 3349.

## Diagnóstico e implementação

ERPRO: valores false criados artificialmente pelo catálogo prevaleciam sobre aliases legados realmente habilitados. A resolução foi centralizada em CommercialLicensingContract::payloadForLicense(), usando somente módulos persistidos. Painel, API e provisionamento agora consomem o mesmo contrato.

Arquivos ERPRO:

- app/Http/Controllers/Api/AppLicenseController.php
- app/Http/Controllers/Platform/ManagedAppController.php
- app/Services/Licensing/CommercialLicensingContract.php
- app/Services/Provisioning/ProvisioningService.php
- tests/Feature/AppLicensingContractTest.php

FeliTalk: a reabertura preservava handoff humano e contexto antigo; a retomada cobria apenas services_context; havia fallback de piloto; o endpoint guiado não diferenciava claramente processado, bloqueado, ignorado e duplicado. A interface web também não oferecia retomada automática.

Foi implementado:

- nova geração de automação ao reabrir, preservando vínculos duráveis;
- motores explícitos guided_scheduling e services_v2;
- remoção do fallback da organização 6;
- validação de tenant, canal, autorização comercial, entitlements e aplicação;
- motivos estruturados de bloqueio;
- correlação e Idempotency-Key;
- continuar ou reiniciar com expected_version;
- reabertura humana ou automática no mobile;
- continuar, reiniciar e reabrir com automação no FeliTalk Web.

Arquivos FeliTalk:

- app/Http/Controllers/Api/Mobile/MobileConversationController.php
- app/Http/Controllers/ConversationAutomationController.php
- app/Http/Controllers/GuidedSchedulingController.php
- app/Services/Scheduling/ServicesAutomationPolicy.php
- app/Services/WhatsApp/ConversationService.php
- resources/views/conversations/partials/contact-sidebar.blade.php
- routes/api.php e routes/web.php
- tests/Feature/GuidedSchedulingTest.php
- tests/Feature/MessageGovernorPhaseThreeATest.php
- tests/Feature/MobilePilotApiTest.php

Contratos:

- POST /api/v1/mobile/conversations/{conversation}/automation/resume
- POST /api/v1/mobile/conversations/{conversation}/reopen
- POST /api/integrations/guided-scheduling/events
- POST /conversations/{conversation}/automation/resume
- POST /conversations/{conversation}/automation/reopen

Flutter: versão 1.9.3+30; pareamento Evolution por telefone/código sem QR nessa jornada; cópia, abertura do WhatsApp, regeneração, expiração e polling; retomada e reabertura; atualização ao retornar do segundo plano; filtros responsivos; mensagens amigáveis de rede/HTTP. InfinitePay permanece desabilitado.

Arquivos Flutter:

- lib/live_app.dart
- lib/live_dashboard.dart
- lib/operations_settings_screen.dart
- pubspec.yaml
- test/operations_settings_screen_test.dart

applicationId preservado: br.com.feliciosolucoes.felitalkservicos.

## Candidato n8n

Arquivo: C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\felitalk-services-1.9.3\docs\n8n\FeliTalk_Agendamentos_Candidate_1.9.3.json

- nome: FeliTalk | Agendamentos | Candidate 1.9.3
- nós: 19
- active: false
- webhook: felitalk-guided-scheduling-1-9-3-candidate
- SHA-256: FE5EAA815C25C5362322FF7DECCCFE9671EFC100515C50B743FC879E42721375
- geração determinística confirmada
- 12 fixtures sintéticas aprovadas
- comparação HMAC em tempo constante, janela de timestamp e vínculo do event ID validados estruturalmente

Credenciais preservadas por referência:

| Nó | Tipo | ID | Nome |
| --- | --- | --- | --- |
| Crypto | crypto | JYtaw6jhThl8JrpG | Crypto account 2 |
| AI Classifier | openAiApi | g1VxK0Rqn1jHSYzD | OpenAI account |
| HTTP Request | httpBearerAuth | KtwdkG3et4Tfy7VE | Bearer Auth account |

Os valores secretos não são exportados. Em outra instância, selecionar ou criar as três credenciais equivalentes nos nós; nunca colar segredos no JSON.

Não havia runtime n8n local. A importação deve ocorrer inicialmente como inativa, com revisão das três credenciais, seguida de ativação controlada e roteamento exclusivo da organização 6. O workflow anterior permanece ativo para os demais tenants.

## Testes

| Suíte | Resultado |
| --- | --- |
| FeliTalk integral | 945 testes; 939 passados; 6 skips; 5525 assertions; exit 0 |
| FeliTalk focado guiado/governor/mobile | 42 testes; 334 assertions; 0 falhas |
| Governor concorrente MySQL | 3 testes; 80 assertions; 0 falhas |
| Criação multiprocessos MySQL | 1 teste; 683 assertions; 0 falhas |
| ERPRO afetado MySQL | 43 testes; 423 assertions; 0 falhas |
| ERPRO integral MySQL | candidato: 368 testes; 2155 assertions; 20 erros; 33 falhas; baseline: 54 ocorrências; nenhuma regressão adicional |
| Flutter test | 37 testes; 0 falhas |
| Flutter format | 33 arquivos; 0 mudanças |
| Flutter analyze | 0 issues no Flutter 3.47.9 / Dart 3.13.7 do baseline |
| n8n estrutural | 19 nós; 12 fixtures; hash determinístico |

Os 43 warnings do conjunto ERPRO afetado são a leitura suprimida de um .env intencionalmente ausente no worktree; o exit code foi 0. Lint PHP e Pint passaram nos arquivos modificados. O Pint integral acusa dívida de formatação preexistente fora deste escopo.

## APK e assinatura

APK técnico: C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\felitalk-servicos-app-1.9.3\build\app\outputs\flutter-apk\app-release.apk

- tamanho: 57778286 bytes
- SHA-256: 94499EE892D225FD9C66EE72665B843012CD7DDA6CB8B6472390DFEAD748DDA0
- apksigner: verificação v2 aprovada; um signer
- certificado SHA-256: 051e291c8c93d395642df88d98345c625c08568e48246196adce6028e8788bba

O APK está assinado com a mesma identidade da versão 1.9.2+29, preserva o applicationId e eleva o versionCode para 30. A atualização sobre a versão anterior é compatível; a validação funcional em aparelho continua sendo gate de homologação.

Configuração segura existente:

- C:\Projetos\felitalk_servicos_192\android\key.properties
- keystore referenciado: C:\Users\Augusto\felitalk-signing\felitalk-servicos-release.jks

O keystore existe e não foi lido, copiado, alterado ou versionado.

Comandos futuros após aprovação:

~~~powershell
Copy-Item -LiteralPath "C:\Projetos\felitalk_servicos_192\android\key.properties" -Destination "C:\Users\Augusto\Documents\Codex\2026-11-14\eu-x20\work\felitalk-servicos-app-1.9.3\android\key.properties"
flutter pub get --enforce-lockfile
flutter build apk --release --dart-define-from-file=config/environments/production.example.json
flutter build appbundle --release --dart-define-from-file=config/environments/production.example.json
& "C:\Android\Sdk\build-tools\36.0.0\apksigner.bat" verify --verbose --print-certs build\app\outputs\flutter-apk\app-release.apk
~~~

Utilizar C:\flutter (Flutter 3.47.9 / Dart 3.13.7), compatível com o lockfile e com a revisão registrada em .metadata. Não usar outro SDK sem revisar conscientemente o lockfile.

## Migrations

Nenhuma migration foi criada ou modificada. Não executar migrate:rollback no rollback desta RC.

## Sincronização de licenças

1. Alterar a licença somente no ERPRO.
2. Salvar para produzir o contrato canônico e o evento de provisionamento.
3. Aguardar o scheduler FeliTalk ou, em homologação autorizada, executar:

~~~bash
/bin/bash deployment/php83-exec.sh artisan erpro:sync --organization=ID
~~~

4. Conferir snapshot local, última validação e entitlements.
5. Não editar o snapshot FeliTalk diretamente.

## Implantação e rollback

FeliTalk: após commit aprovado e merge em main, usar o workflow GitHub existente. Ele chama deployment/deploy-release.sh com o SHA e o artefato. Exigir current/public, health/ready, health/release, marcador público e workers verdes. Não executar bootstrap-cutover novamente, não publicar por FTP e não reenviar delivery_uncertain.

Comando remoto usado pelo workflow:

~~~bash
bash /home/deploy_felitalk/.deploy-bin/deploy-release.sh COMMIT_SHA /home/deploy_felitalk/.deploy-incoming/COMMIT_SHA.tar.gz
~~~

Rollback FeliTalk: voltar atomicamente o symlink current para a release anterior e ativar o runtime anterior; validar readiness, revision e filas; não reverter migrations. O script já restaura o symlink quando um gate do deploy falha.

ERPRO: o workflow atual publica main por FTP e não possui release atômica equivalente. Após autorização, commit, PR e merge disparam .github/workflows/main.yml. Como não há migration nesta RC, o rollback é republicar o commit anterior completo sem alterar banco. O risco de publicação parcial por FTP permanece.

Flutter: rollback instalável exige a mesma chave e versionCode superior; manter a última versão assinada aprovada.

## Pendências e veredito

Pendências:

- runtime n8n descartável e trace integral;
- homologação de handoff, reabertura e comandos atrasados;
- pareamento Evolution e alternância entre apps em aparelho físico;
- instalação e teste funcional da versão 1.9.3+30 em aparelho;
- tratar a dívida preexistente da suíte ERPRO integral em iniciativa separada;
- registrar trace da primeira execução controlada do workflow sem expor dados do cliente.

| Componente | Local | Publicação |
| --- | --- | --- |
| FeliTalk | GO | GO para revisão/commit; homologação pendente |
| ERPRO licensing | GO afetado | GO controlado; falhas integrais não aumentaram em relação ao baseline |
| Flutter | GO funcional/build/assinatura | GO para homologação controlada; validação física pendente |
| n8n | GO estrutural inativo | GO para importação inativa e ativação exclusiva da organização 6 |
| Release consolidada | revisável | GO controlado para a organização 6, com rollback preparado |

Não há declaração de GO comercial amplo. A liberação permanece limitada ao piloto autorizado da organização 6.
