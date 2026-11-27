# FeliTalk Serviços S2 — matriz de autorização

Estado: candidato local para revisão. Não representa plano comercial ativo.

| Capacidade do produto | Entitlement canônico | Permissão/configuração adicional |
| --- | --- | --- |
| Aplicativo e conversas | `attendance` | usuário ativo e não `superadmin` operacional |
| WhatsApp Meta | `whatsapp_meta` | administrador/gerente, configuração de plataforma e canal autorizado |
| WhatsApp Evolution | `evolution` | administrador/gerente, limite de canais e provider configurado |
| Agenda integrada | `scheduling.enabled` | permissão do usuário e vínculo ERPRO da organização |
| Automação conversacional | `automation` | configuração operacional ativa e conversa sem handoff humano |
| Interpretação com IA | `ai` | limites comerciais, rate limit e política de privacidade |
| Transcrição | `audio_transcription` | limite `transcription_minutes` e mídia autorizada |
| Indicadores operacionais | entitlement da fonte (`attendance`, `scheduling.enabled` ou `payments`) | somente agregados que o usuário pode consultar; não criar slug redundante |
| Notificações/lembretes | `scheduling.enabled` + `automation` | preferências da empresa, ledger idempotente e envio governado |
| Recebimentos de serviços | `payments` | papel autorizado e vínculo estruturado com atendimento/cobrança |

Limites efetivos preparados no contrato ERPRO: `agents`, `departments`, `channels`, `automations`, `ai_daily_requests`, `ai_monthly_budget_cents`, `ai_concurrency`, `ai_output_tokens`, `ai_timeout_seconds` e `transcription_minutes`.

Regras:

- o ERPRO permanece a autoridade comercial;
- o FeliTalk consome entitlement sincronizado e não consulta o ERPRO a cada request;
- permissão de usuário, entitlement, configuração operacional e estado de ativação são verificações distintas;
- ausência de entitlement é negada no backend;
- o plano `felitalk-servicos-s2-draft` é criado inativo e vazio de módulos contratáveis até revisão comercial;
- não existe fallback para liberar todas as empresas nem dependência da organização piloto `#6`.

