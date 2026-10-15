# Message Governor G0.2-C — falhas de avaliação

Escopo local da fase: nenhuma ativação, deploy, chamada real a provider ou mudança de schema. Continuam válidas as garantias e restrições da G0.2-A/B em `message-governor-g02b.md`.

## Diagnóstico e decisão

Antes desta fase, uma exceção na avaliação inicial em `OutboundDispatchService` virava `internal_error_fail_open`. Automações sem janela de deduplicação efetiva podiam alcançar o provider. No caminho atômico, exceções de avaliação, persistência ou lock já interrompiam o envio, mas deixavam a intenção sem motivo específico. O resolver da G0.2-A retornava OFF tanto para desativação intencional quanto para configuração inválida/indisponível. Uma falha depois da chamada externa podia deixar `sending` sem marcador explícito de reconciliação se a gravação do resultado falhasse.

| Modo/estágio | Humano, transacional, high/critical ou não aplicável | Automação elegível |
| --- | --- | --- |
| OFF explícito/ausente, antes do provider | Fluxo normal e controles obrigatórios | Fluxo normal e controles obrigatórios |
| SHADOW, falha de avaliação | Envio permitido após controles obrigatórios; motivo `shadow_evaluation_failed` | Igual; não registrar `shadow_would_suppress` |
| ENFORCE, falha de política antes da reserva | Continuidade quando a política não se aplica; autorização/licença/provider continuam obrigatórios | `pending`, `evaluation_failed`, evento durável `failed`; provider não chamado |
| ENFORCE, erro de lock/avaliação/persistência sob lock | Nenhuma chamada externa no trecho atômico | Transação reverte; diagnóstico pré-provider; replay só sob guardas |
| Configuração inválida ou leitura indisponível | Não ativa política automaticamente; controles obrigatórios ainda operam | Potencialmente governada fica retida quando o teto legado permite ENFORCE |
| Após claim, falha de revalidação comprovadamente antes do adapter | O claim específico pode retornar a `pending` | Mesmo comportamento; `safety_revalidation_failed` documenta a prova pré-provider |
| Após entrada no adapter ou possível aceitação | Nunca inferir não envio pela ausência de resposta/log | `sending`/`delivery_uncertain` e `requires_reconciliation`; sem retry automático |

O resultado do resolver expõe `resolution_status`: `resolved`, `explicit_off`, `absent_configuration`, `invalid_configuration`, `read_failed` ou `invalid_identity`. A configuração inválida ainda resolve modo OFF; não há ativação implícita. O dispatcher só segura uma categoria potencialmente governada com teto legado ENFORCE. Se o teto é OFF ou SHADOW, a falha técnica não transforma o modo em supressão. Identidade inválida é falha de segurança e não autoriza envio. As exceções de high/critical, humano, integração, transacional, template/notificação seguem as elegibilidades já existentes; esta fase não redefine prioridades ou menus.

## Recuperação

Falha pré-provider mantém a mesma mensagem `pending`, grava `governor_status=evaluation_failed`, `governor_reason_code=policy_evaluation_failed` e `payload.governor_failure` com estágio, contador, limite e horário. Ao atingir `message_governor.retry.max_attempts` (padrão 2), o motivo passa a `policy_evaluation_exhausted` e o dispatch recusa novas avaliações da mesma intenção. Não há retry automático. O evento `message.send_requested` fica `failed`; após sanar a causa, `messaging:resolve {id} retry` permite **somente** evento falho e mensagem ainda `pending`, tenant/conversa conferidos, sem external ID, sem incerteza, abaixo do limite e sem tentativa externa. A exceção é o claim restaurado por falha da revalidação comprovadamente anterior ao adapter. O scheduler existente reprocessa o mesmo evento. Use `messaging:inspect {id}` antes; a ação `skip` encerra o evento sem envio. Esgotamento pede revisão operacional, não alteração improvisada de SQL.

Falha de banco pode impedir a gravação do diagnóstico; nesse caso o evento falho e os logs de erro são as evidências disponíveis. Uma mensagem `sending` sem marcador de restauração pré-provider **não** é automaticamente recuperável: a falha pode ter ocorrido depois de entrar no adapter. A falha de persistência de resultado após a chamada tenta marcar `delivery_uncertain`/`requires_reconciliation`; se até essa marcação falhar, o log `message_governor.provider_result_persistence_failed` e `sending` exigem investigação manual. Não use `messaging:resolve retry` para esse caso.

## Observabilidade e limites

Correlacione por `organization_id`, `whatsapp_instance_id`, `conversation_id`, `message_id` e ID do evento: `message_governor.evaluation_failed`, `message_governor.pre_provider_failed`, `message_governor.dedup_atomic_failed`, `message_governor.safety_revalidation_failed`, `message_governor.evaluation_recovered`, `message_governor.attempts_exhausted`, `message_governor.provider_result_persistence_failed`. Logs não devem conter texto da mensagem, payload integral ou credenciais. `messaging:health` já agrega eventos falhos e pendências; configure alerta para crescimento sustentado de `evaluation_failed`/eventos falhos por tenant e instância, sem dashboard novo nesta fase.

Não há prova de carga de produção, smoke real de Meta/Evolution ou homologação visual/operacional. A G0.2-C local não autoriza go-live. Antes de ativar, validar reconciliação, alertas, latência, locks e volume em staging isolado; a G0.2-D trata prioridade e a G0.2-E trata menus separadamente.
