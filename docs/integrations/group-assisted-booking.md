# Sprint — reserva assistida de grupo (Fases 4 e 5)

Dependências operacionais: ERPRO #70 e #72; FeliTalk #90 para semântica e alterações de rascunho. Feature flag por organização services_automation.group_booking_enabled (off por padrão), em conjunto com group_intake_enabled e group_beneficiary_names_enabled.

No drawer de Agenda Integrada, operador com permissão de resposta e handoff valida cada beneficiário no ERPRO; vínculo não altera contato solicitante. Consulta combinações independentes, consecutivas (ordem do rascunho), simultâneas (um serviço por pessoa), sem sobreposição de profissional/cliente. Busca limitada a 24 chamadas, 4 profissionais, 40 slots, 5 resultados; não prova inexistência de outras opções. Oferta 5 minutos não é hold. Após confirmação explícita do cliente atestada pelo operador, tentativa imutável persistida antes do POST atômico no ERPRO, idempotência estável e resultado validado. Em falha ambígua, estado bloqueado para conciliação/retry da mesma operação; não gerar nova chave. Revalidação de preço, duração e conflitos no ERPRO. Push genérico por reserva via outbox; lembretes de terceiros não autorizados automaticamente.

Não é conclusão autônoma pelo WhatsApp: interface assistida é o primeiro caminho seguro para terceiros; preferências/consentimento são confirmados pelo operador. Não há cancelamento em lote ou recuperação automática de tentativa incerta. Homologar UI, browser, permissões, expiração, falhas, concorrência, resposta remota e notificações antes de habilitar. Sem migration no FeliTalk. Rollback por flag após conciliar operações pendentes. Nenhum merge/deploy automático.

## Confirmação pelo cliente
Depois de #90, habilitar separadamente group_customer_confirmation_enabled. O operador pode enviar a proposta revisada e devolver à automação, sem atestar confirmação que não ocorreu. O cliente confirma o código único; a reserva é criada pelo worker somente após confirmação real. A revisão assistida continua disponível. A versão #90 precisa estar publicada antes de habilitar. Uma tentativa pendente não pode ser reiniciada sem conciliação.

## Consulta de conciliação
O botão Consultar operação no ERPRO consulta a chave imutável via GET sem repetir POST. Se o grupo está committed, valida quantidade, identidade, serviço, profissional, início e status antes de registrar os IDs. not_found mantém a tentativa bloqueada; não cria automaticamente outra operação. A reserva assistida/retry exige consentimento confirmado pelo operador.
