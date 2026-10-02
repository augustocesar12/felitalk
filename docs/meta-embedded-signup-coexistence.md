# Meta Embedded Signup e Coexistence — auditoria local

## Fluxo de conexão

As telas de canais e onboarding carregam `public/js/meta-embedded-signup.js`. O código aguarda separadamente o authorization code do `FB.login` e os dados do evento `WA_EMBEDDED_SIGNUP`. `FINISH` seleciona `cloud_api`; `FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING` seleciona `coexistence`. Um callback inicial com `status=unknown` não conclui nem cancela a tentativa. Sem code válido, não há troca OAuth nem criação de canal; após 90 segundos a interface pede nova tentativa.

Cada tentativa também envia diagnóstico sanitizado para `POST /settings/whatsapp/meta/diagnostics`. A auditoria registra somente o estágio, um identificador aleatório da tentativa, o status OAuth em lista fechada, a presença (boolean) de `authResponse`, code, WABA e Phone Number ID, o tipo conhecido do evento e o sufixo do Configuration ID obtido da configuração ativa no servidor. Authorization code, access token, payload bruto da Meta e IDs completos não são enviados nem persistidos. Falha no diagnóstico não bloqueia o Embedded Signup.

O backend troca o code por token, consulta os números da WABA e valida o ID recebido. Para Coexistence sem ID, prefere `is_on_biz_app` quando a Graph API o fornece; se esse campo não for suportado, aceita somente uma lista com um único número. Havendo ambiguidade, recusa a conexão. O número é bloqueado durante a conexão e não pode ser associado a outra organização. Cloud API tradicional chama `/register` e guarda o PIN criptografado. Coexistence não chama `/register` e não guarda PIN. Ambos assinam `/{waba_id}/subscribed_apps` e gravam `cloud_api_authorization_flow=embedded_signup` separadamente de `cloud_api_connection_mode`.

Conexões antigas com `cloud_api_connection_mode=embedded_signup` continuam reconhecidas como gerenciadas pela Meta na tela de preferências e na ação de desconectar. Não houve migration nem alteração automática dos dados antigos.

## Webhook

GET e POST usam `/webhooks/whatsapp-cloud-api`, no host canônico de `APP_URL`. Se `APP_URL` de produção for `https://atendimento.felitalk.com.br`, a Callback URL na Meta deve ser `https://atendimento.felitalk.com.br/webhooks/whatsapp-cloud-api`. A URL atualmente apontada para `atendimento.erpro.cloud` não é a rota deste FeliTalk, salvo se essa origem encaminhar explicitamente para o host canônico; esse encaminhamento não foi verificado nesta auditoria local.

O Verify Token é o valor **exato** de `MetaEmbeddedSignupSetting::active()->verify_token`, exibido em **Plataforma → Meta → Webhook da Meta**. O token é gerado quando a configuração é criada; não deve ser copiado para documentação ou logs. O POST exige `X-Hub-Signature-256`, calculado por HMAC SHA-256 com `MetaEmbeddedSignupSetting::active()->app_secret` (com fallback para o secret da instância). Os valores são secretos e não são enviados ao navegador.

`messages` e `statuses` são processados. `smb_message_echoes`, `history` e `smb_app_state_sync` são autenticados e recebem ACK, inclusive quando não trazem Phone Number ID mas trazem WABA ID. Eles ainda não são projetados em conversas/contatos. Antes de depender de sincronização histórica ou espelho de mensagens do Business App, será necessária uma etapa separada de processamento idempotente, sem disparar respostas automáticas para histórico ou echoes.

## Limites da auditoria

O retorno observado em produção (`status=unknown`, `authResponse=null`) não fornece authorization code. O patch elimina a mensagem prematura e aceita eventos em qualquer ordem, mas não pode criar um code que a Meta não devolveu. Validar novamente o fluxo real com a configuração OAuth de produção. Nenhuma configuração externa foi modificada.

## Validação em produção de 23/09/2026

O release `cabfd31b81b826364cbea5d319ae3114c7536e0f` passou na CI e foi publicado com `auth_type=rerequest` no `FB.login`, para renovar a autorização quando o usuário já passou pelo cadastro. O arquivo JavaScript servido pelo host teve o mesmo SHA-256 da cópia local (`63f314f91abc71661acd30bcc1e3302dd3418452aefc6d9482e85e10002421d9`). `/health/release` mostrou o SHA novo, e `/health/ready` respondeu `ready` com todos os 11 checks `ok`.

O usuário concluiu a janela da Meta após essa publicação. O FeliTalk voltou a mostrar `A Meta não devolveu o código de autorização`; nenhuma chamada de conexão chegou ao controller, nem um novo canal Meta foi criado. Assim, o `rerequest` isoladamente não resolveu o retorno OAuth. A tela de análise do app ERPRO mostra `whatsapp_business_messaging` e `whatsapp_business_management` aprovados, mas `business_management` apenas como `Pronto para teste`. O System User Token guardado no servidor tem as permissões WhatsApp, porém a consulta Graph `/{business_id}/owned_whatsapp_business_accounts` devolveu HTTP 403, código 200, exigindo `business_management`. Isso comprova uma limitação de acesso do token técnico, mas não comprova que ela seja a causa da ausência do `authResponse.code` do usuário.

Não associar a WABA a um tenant com o System User Token da plataforma nem marcar o canal como conectado sem o code e a validação da conta/número no fluxo autorizado. O canal Evolution existente para o mesmo telefone permanece separado.
