# Onboarding do FeliTalk

## Escopo

O onboarding prepara um tenant já contratado. O ERPRO permanece como autoridade de produto, plano, licença, entitlements e limites. O fluxo não contrata, cobra, ativa, suspende ou revoga licenças.

## Estado persistente

`organization_onboardings` mantém um registro único por organização com `status`, `current_step`, datas, último erro seguro e metadata. Os estados são `not_started`, `in_progress`, `completed`, `blocked` e `error`. A URL ou o navegador não definem a posição; o backend valida toda transição.

`onboarding_events` registra UUID, organização, ator, etapa, instante e metadata sanitizada. Os mesmos eventos são espelhados no mecanismo existente `platform_audit_logs`. Eventos emitidos: `onboarding.started`, `onboarding.step_completed`, `onboarding.channel_started`, `onboarding.channel_connected`, `onboarding.channel_failed` e `onboarding.completed`.

## Licenciamento

- `pending_activation`: mostra espera amigável e não conclui.
- `licensed`: permite iniciar, avançar e concluir.
- `suspended` e `revoked`: preservam configurações e bloqueiam o avanço.
- `legacy_local`: não é forçado pelo novo wizard e recebe estado compatível de concluído. A migração comercial permanece para uma fase controlada.

Uma alteração posterior da licença sincroniza o bloqueio do onboarding sem apagar canais, departamentos, equipe ou histórico. O onboarding nunca muda `licensing_status`.

Antes da licença, o fluxo distingue o registro global da aplicação e o provisionamento do tenant. Novos tenants somente recebem onboarding quando `platform_registration=registered`, `provisioning_status=provisioned` e `licensing_status=licensed`. Organizações antigas usam `legacy_provisioned` e não refazem o fluxo.

## Etapas

1. Organização: empresa, produto, plano, status e recursos comerciais somente leitura.
2. WhatsApp: conduz aos fluxos existentes Meta ou Evolution conforme entitlements.
3. Departamentos: reutiliza o cadastro e as propriedades que já geram o menu dinâmico.
4. Equipe: reutiliza usuários, papéis, permissões e vínculos com departamentos.
5. Configuração: conduz a horários, SLA, responsáveis, visibilidade e regras básicas existentes.
6. Finalização: valida licença, tenant, canal, webhook, departamento, administrador e permissão.

O usuário pode voltar a etapas já concluídas, fechar o navegador e continuar mais tarde. Após `completed`, problemas operacionais futuros geram alertas nos módulos correspondentes, mas não reiniciam o onboarding.

## Meta Embedded Signup

O controller e `MetaEmbeddedSignupService` existentes continuam responsáveis pelo fluxo da Meta. App Secret, access token, PIN e verify token não são enviados ao frontend. O nonce passou a ser persistido, com hash e expiração, no estado do tenant; não depende mais da sessão. O callback é de uso único, salvo quando o mesmo Phone Number ID já está conectado ao mesmo tenant, caso em que retorna idempotentemente a instância existente. Um Phone Number ID de outro tenant continua sendo rejeitado.

O serviço preserva a validação da WABA, registro do telefone, assinatura de webhook, criptografia e transação existentes. Falhas externas retornam mensagem segura; logs e eventos não recebem token nem payload sensível.

O campo histórico `organization.settings.onboarding_status` ainda é atualizado pelo Meta para compatibilidade temporária. Ele não é a fonte de verdade nem conclui o novo onboarding.

## Evolution

O provisioning, QR Code, pairing code, locks, recuperação, consulta de estado e webhook existentes foram mantidos. O backend exige entitlement antes de iniciar, registra eventos da etapa e atualiza somente o canal. Conectar Evolution não conclui o wizard inteiro.

## Diagnóstico e troubleshooting

O diagnóstico não envia mensagens. Ele exige uma licença `licensed`, organização ativa com identidade externa, instância ativa e conectada, configuração de webhook, departamento ativo e administrador ativo. FeliMeet é apenas exibido como disponível ou não contratado; nenhuma integração foi criada nesta fase.

Se o Meta não iniciar, verifique a configuração pública da plataforma e o entitlement `whatsapp_meta`. Se o callback expirar, inicie uma nova autorização. Se Evolution não iniciar, confira o entitlement `evolution` e a configuração global do provider. Para bloqueios gerais, confirme primeiro `licensing_status` e a última sincronização do ERPRO.

## Segurança e isolamento

Todas as consultas do wizard usam a organização do usuário autenticado. Apenas usuários com a permissão administrativa existente (`canManageCompanySettings` / `canManageWhatsappInstances`) podem operar o fluxo. IDs de instâncias continuam filtrados por organização; departamentos e usuários são carregados pelo relacionamento do tenant. Constraints únicas impedem dois estados de onboarding para a mesma organização, e locks/transações protegem início, callbacks e conclusão concorrentes.
