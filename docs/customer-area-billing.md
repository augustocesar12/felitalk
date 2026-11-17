# Área do cliente: cobranças geradas

A rota `/customer-area` continua exclusiva do administrador da organização. A seção financeira lê apenas `subscription_invoices` vinculadas à assinatura do tenant autenticado e mostra até 12 cobranças já emitidas. Cobranças em `processing` ou `failed` não são exibidas como prontas. A página de pagamento usa a rota assinada existente; nenhum token ou payload do gateway é enviado à view.

O Dashboard mostra um aviso quando há cobranças `pending`. O aviso liga diretamente à seção financeira da área do cliente. A área não apresenta agendamentos nem oferece aquisição de addons nesta etapa.

As tabelas locais de cobrança são legadas e continuam sem autoridade para conceder plano ou entitlement a organizações sob ERPRO. A evolução de contratação e cobrança de addons depende do contrato comercial e das APIs do ERPRO.

Na reabertura automática de uma conversa, o último ID de evento de domínio do atendimento encerrado fica no metadata. O worker mantém a ordem dos eventos do novo ciclo, ignorando bloqueios de eventos antigos com falha. O evento antigo permanece registrado para auditoria e recuperação administrativa.
