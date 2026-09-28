# Fase 1A — inventário CustomerCompany

## Domínio existente

- `Organization` é o tenant SaaS. Todas as entidades operacionais carregam
  `organization_id`; ela não representa a empresa cliente atendida.
- `Contact` pertence a uma organização, é identificado no WhatsApp por telefone
  e metadata de provider, possui tags N:N e continua independente.
- `ContactService::findOrCreateFromWhatsapp` é o ponto maduro de identidade
  inbound para Meta, Evolution API e Evolution Go. A chave de busca sempre inclui
  organização e telefone. A Fase 1A não cria um segundo cadastro de contatos.
- `Conversation` pertence ao tenant, referencia `Contact`, departamento atual e
  atendente responsável. Conversas antigas e B2C podem continuar sem empresa.
- `ConversationService` reutiliza conversas abertas ou fechadas recentemente por
  contato e canal. O resolver empresarial roda depois dessa resolução.
- `DepartmentHierarchyService` e `ConversationPermissionService` definem a
  visibilidade por departamento, descendência, responsável e atendente.
- `User` usa os papéis admin, manager, responsible, attendant e viewer, além da
  participação N:N em departamentos. A autorização de empresas reutiliza o
  escopo departamental e distingue cadastro, vínculo operacional e validação.
- Tags existem para contatos por `contact_tag`; não há tags genéricas para
  empresas. Não foi criado um segundo mecanismo nesta fase.
- Campos customizados genéricos não existem. `metadata`/JSON é usado em vários
  domínios; CustomerCompany recebe `custom_data` para evolução compatível.
- `AuditTrail` é o ledger genérico de auditoria. `ConversationEvent` compõe a
  timeline operacional da conversa. Ambos foram reutilizados.
- A busca de conversas considera mensagem, contato e telefone. A busca de empresa
  foi implementada no módulo próprio por razão social, fantasia, documento e
  contatos relacionados, sem alterar a busca global existente.
- `ConversationAttachment` é o registro canônico de arquivos de conversa.
  `AttachmentStorageService`, quota, OCR, transcrição e deletion outbox continuam
  sendo a única infraestrutura documental.
- O portal administrativo usa controllers tenant-aware, validações `Rule::exists`
  limitadas à organização e checagens explícitas após route model binding.

## Conflitos semânticos avaliados

- `Organization`: tenant contratante, não empresa cliente.
- `Contact`: pessoa ou identidade atendida, não conta empresarial.
- `CrmOpportunity`/`Opportunity`: oportunidade comercial, não cadastro mestre de
  cliente empresarial.
- `StaffMember`, `Student` e estruturas escolares são especializações legadas e
  não atendem ao domínio B2B genérico.
- Não havia model, tabela ou fluxo equivalente a CustomerCompany no código ou
  histórico Git pesquisado por `customer_company`, `customer_companies`,
  `customer company` e `empresa cliente` nos arquivos de aplicação e migrations.
  A busca ampla no histórico encontrou um textconv legado de DOCX incompatível;
  ele não contém implementação executável e foi excluído da busca técnica.

## Arquitetura adotada

- `customer_companies` é tenant-aware e possui documento fiscal opcional,
  departamento e responsável interno opcionais e status extensível.
- `customer_company_contact` representa o vínculo N:N, papel, cargo, contato
  principal e observações. Validação de aplicação impede relações cross-tenant.
- `conversations.customer_company_id` é nullable e usa `nullOnDelete`; nenhuma
  conversa ou contato é apagado com a empresa.
- `Conversation.metadata.company_resolution` registra `status`, `source` e
  horário. As fontes iniciais são manual, contexto persistido, relação única e
  tax ID explícito. Múltiplas empresas sem evidência permanecem unresolved.
- A empresa 360 agrega anexos das conversas visíveis. Não copia binários, não
  cria objeto R2 e não altera quota.
- O cadastro usa tipos fiscais explícitos. Quando o tipo é CNPJ, os 14 dígitos e
  seus verificadores são validados; documentos estrangeiros permanecem flexíveis.
- A sidebar da conversa permite vincular uma empresa existente ou iniciar o
  cadastro de uma nova. O salvamento vincula o contato e define o contexto da
  conversa na mesma transação, sempre dentro do tenant e das permissões de
  departamento.

## Matriz operacional de empresas

- Atendente ativo: visualiza empresas dos seus departamentos, vincula e
  desvincula contatos permitidos e cria empresa somente como `draft`. Não edita
  os dados mestres nem ativa o cadastro.
- Responsável ou gestor de departamento: edita e valida empresas do próprio
  escopo, inclusive promovendo `draft` para `active`.
- Administrador e gestor global: administram e validam empresas em todo o
  tenant.
- Viewer: somente leitura conforme a visibilidade já permitida; não cria, não
  vincula e não valida.
- Na abertura de atendimento, o seletor contém somente empresas ativas já
  vinculadas ao contato e visíveis pelo escopo departamental do usuário.

## Evolução documental recomendada

No curto prazo, manter `ConversationAttachment` como arquivo canônico e avaliar
uma tabela `DocumentLink` para associar o mesmo arquivo a empresa, contato ou
processo sem duplicação física. Uma entidade `Document` genérica só deve ser
introduzida quando arquivos sem conversa tiverem requisitos próprios de ciclo de
vida. Nesse caso, ela deve obrigatoriamente reutilizar `AttachmentStorageService`,
quota e deletion outbox. A decisão fica adiada até o domínio de documentos
genéricos e Processos ser especificado.

## Limite atual

A conversa possui um único contexto empresarial principal. Mudanças manuais são
auditadas e não reatribuem mensagens ou documentos históricos. Caso atendimentos
com alternância frequente entre empresas se tornem comuns, uma futura associação
por trecho/mensagem poderá ser avaliada sem alterar o MVP atual.
