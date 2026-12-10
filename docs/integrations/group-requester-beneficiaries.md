# Beneficiários declarados vinculados ao solicitante

Dependência: ERPRO PR #81 (campo opcional beneficiary_name em appointment-groups, persistência em notes e integration_metadata, retorno em conciliação). Implantar ERPRO primeiro. Flag FeliTalk services_automation.group_requester_beneficiaries_enabled desabilitada por padrão; depende de group_beneficiary_names_enabled e, para planejar, group_booking_enabled.

Na revisão assistida, o operador pode vincular o acompanhante com nome declarado ao único cadastro ERPRO já associado ao contato solicitante. A API recebe link_mode=requester_beneficiary e resolve customer_id no backend, verifica autorização, tenant, vínculo e versão sob lock. Nenhum cadastro adicional e nenhuma alteração do vínculo externo. A opção antiga de cadastro distinto continua disponível. A confirmação do grupo continua explícita e a tentativa imutável.

Horários distintos/independentes ou consecutivos: a proteção conservadora de sobreposição por customer_id permanece; simultaneidade sob o mesmo responsável não é suportada neste incremento. Não enviar lembretes para terceiros. Não ativar antes de homologar POST/replay/GET, agenda, falhas e CI. Rascunhos existentes podem ser revisados sem repetir a coleta. Nenhuma migration ou alteração do JSON n8n necessária.
