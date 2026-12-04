# Issue #82 — Histórico do atendimento atual por empresa

## Causa
DepartmentHierarchyService::visibleMessagesQuery limita mensagens pelo department_id original e hierarquia, mesmo após transferência do atendimento. O resumo interno e a notificação para WhatsApp são fluxos distintos. A transferência não implica perda física de mensagens.

## Parâmetro
Em Organização e recursos, opção Histórico do atendimento entre departamentos: Restrito por departamento (padrão) ou Integral no atendimento atual. Persistência booleana em organizations.settings.share_current_conversation_history; ausente ou valor diferente de true mantém comportamento anterior. Sem migration. Uma alteração vale também para conversas existentes.

## Limites
- Somente leitura de mensagens da conversa WhatsApp selecionada, quando o usuário da mesma empresa já tem visibilidade sobre ela por departamento/hierarquia ou atribuição; mantém política anterior para outras conversas do mesmo contato/canal.
- Não amplia permissões para visualizar conversas, portal interno, viewers, acessos embedded/platform ou outras organizações. Não altera a autorização de edição e exclusão.
- Anexos da conversa selecionada seguem o mesmo opt-in na galeria e checagem individual; permanecem os controles de licença, storage e download. Portal geral de anexos conserva filtro por departamento.
- O resumo de transferência (interno e WhatsApp), os eventos de transferência, os envios e a timeline de auditoria não são modificados.

## Homologação
Executar ConversationTransferTest, DepartmentHierarchySettingsTest, OrganizationSettingsTest e regressão completa em banco de testes descartável. Usar dois atendentes de departamentos distintos e um atendimento sintético: com parâmetro off, o destino não vê mensagens anteriores do outro setor; com on, vê e pagina o atendimento atual e seus anexos; outros atendimentos de setores sem acesso continuam ocultos. Testar reversão, falta de acesso à conversa, isolamento entre empresas e permissões de administrador/gestor. Validar interface web e app móvel (consulta compartilhada) em homologação. Sem deploy ou habilitação automática.
