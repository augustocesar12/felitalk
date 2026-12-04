# Fase 2B — beneficiários de grupo

Dependência operacional: ERPRO PR #70, que exclui registros apagados e cadastro do estabelecimento em GET customers/{customer}.

- Flag por organização: services_automation.group_beneficiary_names_enabled=true, além de group_intake_enabled. Desabilitada por padrão.
- Ao terminar a coleta de serviços e datas, solicita o nome declarado de cada beneficiário não identificado como self. Nome declarado não é identidade verificada.
- Após handoff, operador autenticado com SchedulingAccess pode GET /conversations/{conversation}/scheduling/group-beneficiaries e POST /conversations/{conversation}/scheduling/group-beneficiaries/{request-id} com customer_id, expected_version e identity_confirmed=true. O operador deve verificar identidade e autorização do beneficiário fora do bot antes de confirmar. O endpoint verifica o cadastro existente no ERPRO e registra ID, operador e data por solicitação; não retorna dados de terceiros ao WhatsApp. Não substitui ExternalReference do solicitante, não cria cliente, não reserva.
- Self exige vínculo de contato único; third_party não pode reutilizar o ID do solicitante. Não se assume que compartilhar telefone autoriza acesso. Não é verificação automática de identidade.
- Controle otimista de versão e bloqueio de linha na gravação. Acesso só com handoff ou atribuição humana. Não há tela nova: API web autenticada para homologação e futura UI.
- Não ativar antes de aprovar ERPRO #70, CI e homologação. Rollback: desativar flag; nenhuma migration. Não usar o vínculo como autorização de consulta de agendamentos; revalidar no momento de reservar.
