# Área do cliente: cobranças geradas

A rota `/customer-area` continua exclusiva do administrador da organização. Para organizações licenciadas pelo ERPRO, a seção financeira lê o resumo `billing` da última validação autenticada da licença, armazenado em `organization_licenses.snapshot`. A sincronização agendada atualiza esse resumo sem consultar o ERPRO em cada acesso. São mostradas até 12 cobranças geradas para o cliente comercial vinculado à licença, com URL de pagamento Asaas validada. Quando o resumo ainda não chegou, a interface informa que a sincronização está pendente.

Para organizações com licenciamento local legado, a seção lê `subscription_invoices` vinculadas à assinatura do tenant autenticado. Cobranças em `processing` ou `failed` não aparecem como prontas. A página de pagamento usa a rota assinada existente; nenhum token ou payload do gateway é enviado à view.

O Dashboard mostra um aviso quando há cobranças `pending`. O aviso liga diretamente à seção financeira da área do cliente. A área não apresenta agendamentos nem oferece aquisição de addons nesta etapa.

O administrador também vê o atalho da Área do Cliente no menu lateral compacto das telas de atendimento. Um badge mostra a quantidade de cobranças em aberto da própria organização, com limite visual de `99+`. A contagem usa o snapshot local do ERPRO ou as faturas legadas do tenant; nenhum acesso ao ERPRO ocorre ao renderizar o menu.

As tabelas locais de cobrança são legadas e continuam sem autoridade para conceder plano ou entitlement a organizações sob ERPRO. A evolução de contratação e cobrança de addons depende do contrato comercial e das APIs do ERPRO.

Na reabertura automática de uma conversa, o último ID de evento de domínio do atendimento encerrado fica no metadata. O worker mantém a ordem dos eventos do novo ciclo, ignorando bloqueios de eventos antigos com falha. O evento antigo permanece registrado para auditoria e recuperação administrativa.
