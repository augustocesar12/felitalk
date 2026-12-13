# Agendamento compartilhado — candidato 1.11.0-homologation.1

Sem migration: usa organização/settings, aplicação de integração, receptor e entrega existentes. Nenhuma empresa é habilitada por padrão. A API legada e o JSON 1.10.0 não mudam.

## Homologação

1. No Super Admin autorize o host do n8n. Configure no servidor FELITALK_SHARED_GUIDED_WEBHOOK_URL com a URL HTTPS exata do novo webhook (sem query/fragmento) e FELITALK_SHARED_GUIDED_BEARER_HASH com SHA-256 hexadecimal de um segredo aleatório de no mínimo 32 caracteres. Guarde o segredo exclusivamente em um cofre/credencial Bearer Auth do n8n; não envie por chat, não grave em Git. Atualize cache de configuração e reinicie workers quando necessário.
2. Importe uma única vez docs/n8n/FeliTalk_Agendamentos_Shared_1.11.0_Homologation.json. Se necessário, ajuste uma vez o host FeliTalk nos quatro nós HTTP. Selecione a mesma credencial Bearer central em Resolve Signed Event, Future Context API, Future Structured API e Operational Guided Turn. Não configure Crypto nem X-Client-Id. Mantenha desativado o salvamento de payloads de execução. Verifique versão do n8n e suporte rawBody.
3. Por empresa, use aplicação técnica ativa com messages:send e IP permitido; seu segredo não é enviado ao n8n. Cadastre receptor com URL global e HMAC individual, eventos message.received e (opcional) message.transcribed em receptores explícitos. No Super Admin > Automações > Agendamento compartilhado, informe empresa, Client ID e modo shadow. Não substitua o receptor operacional existente na homologação.
4. Publique/ative o workflow no n8n somente no ambiente controlado e teste conectividade. Teste duas organizações com HMACs distintos, tentativa cruzada de grant, licença revogada, eventos repetidos, áudio, fallback e handoff. Teste de conectividade não é evidência de execução operacional.
5. Só depois de homologar, configure um único receptor operacional por evento/empresa, ambiente production/release production, teste bem-sucedido, modo operacional e motor externo conforme configuração existente. Desative o receptor antigo antes do corte. A API operacional continua exigindo autorização comercial, contexto, Governor e idempotência existentes. AI permanece desligada nesta versão.
6. Rollback: modo disabled no vínculo, motor interno se necessário, receptor antigo conforme procedimento de retorno. Desabilitar o receptor ou aplicação, alterar segredo ou revogar licença invalida novas chamadas autorizadas. Não reenvie uma operação incerta sem reconciliação.

## Contrato

POST /api/v1/automation/shared-guided/resolve recebe corpo HTTP original como string, event_id, timestamp, signature, signature_version; valida Bearer central, HMAC individual, evento real concluído e entrega ao receptor exato. automation.test retorna confirmação sem grant. O grant criptografado expira no máximo em cinco minutos e vincula entrega, aplicação e segredo vigente. Contexto e POSTs exigem Bearer + X-FeliTalk-Event-Grant; POSTs exigem o ID do evento também em Idempotency-Key e identidade exata da mensagem/conversa/empresa. Não é credencial de API genérica. A política de IP e rate limit da aplicação permanece. A operação exige publicação, modo operacional explícito e versão de contexto.

Candidato para revisão, não produção: validar n8n real e CI completo. Não habilitar IA ou ampliar para outros perfis neste incremento.
