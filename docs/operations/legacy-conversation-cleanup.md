# Limpeza de atendimentos antigos

No painel de super admin, abra **Empresas → empresa → Limpar atendimentos antigos**.
Informe a data da última mensagem que marca o fim do histórico antigo e gere a prévia.
Confira a empresa, a quantidade e a amostra de atendimentos. Para executar, digite o
nome exato da empresa e sua senha. A operação processa até 200 atendimentos por vez;
gere outra prévia para continuar se houver mais.

O corte usa o fuso horário da empresa. Atendimentos sem mensagens usam a data de
criação. Um atendimento com mensagem posterior ao corte fica fora, mesmo se o campo
`last_message_at` estiver desatualizado. Atendimentos com mensagens de saída pendentes,
em envio ou com falha também ficam fora para evitar interferência em entregas.

Cada atendimento selecionado é encerrado e excluído logicamente. Nenhuma mensagem de
encerramento é enviada ao contato. Mensagens, eventos e o próprio atendimento
continuam no banco para auditoria. A operação é registrada em `platform_audit_logs`
com empresa, operador, data de corte e quantidade processada. Novas mensagens do
contato iniciam um novo atendimento, pois o atendimento oculto não é localizado pela
consulta normal de conversas.

Antes de executar em produção, confirme o tenant e a data de corte com o cliente.
Não use este recurso para excluir fisicamente dados nem para tratar mensagens com
entrega incerta; essas precisam de revisão operacional separada.
