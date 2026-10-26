# Cadastro e reconexão de canais Evolution

Correção derivada da release `27efc23`, sem incluir o candidato Governor.

## Diagnóstico e comportamento

O botão genérico enviava `instance_id=null`; o backend selecionava a última
instância ativa e retornava `already_connected`. Isso não era cadastro novo.
O telefone preenchido também impedia a consulta à identidade real do provider.

- A tela de canais passa a oferecer **Adicionar canal por QR Code**, com
  `intent=add` e UUID da tentativa. Reconectar exige o ID do canal selecionado.
- O endpoint existente reserva a tentativa em `settings.onboarding_attempt_id`,
  por tenant/provider. Usa o lock de conexão compartilhado e uma transação curta
  com lock da organização; nenhuma chamada ao provider acontece nessa transação.
- Repetir a mesma tentativa reutiliza o registro e o remote ID conhecido.
  Uma tentativa inativa não é reativada. Clientes da API sem `intent` mantêm
  a retomada anterior para compatibilidade. As telas Canais e onboarding
  enviam explicitamente `add` ao adicionar um canal.
- A resposta fornece `instance_id`; polling/retry não escolhem outro canal.
  O modal mantém o UUID durante retry/reabertura na mesma página e ignora
  respostas de uma abertura anterior. Após recarregar, use Reconectar no canal
  pendente da listagem, não um novo cadastro.
- Onboarding, lifecycle autenticado e Verificar usam o mesmo serviço para
  observar o número pelo provider. Número vazio pode ser preenchido. Um número
  já estabelecido e divergente NÃO é substituído, mesmo sem histórico visível:
  um inbound poderia estar sendo criado concorrentemente.
- A lista mostra o número observado e avisa sobre a divergência com o cadastro
  anterior. A identidade canônica e os históricos ficam intactos; a observação
  não altera roteamento, `usesSameChannelAs`, mensagens ou destinatários.

## Limites e validação operacional

Sem migration ou endpoint novo. Não altera licenciamento, Meta, n8n, Governor,
credenciais técnicas, nem implementa logout/desconexão Evolution.

O conflito 1609/8598 requer revisão técnica antes de mudar a identidade canônica
ou separar históricos já existentes. Não há script que reescreva esses dados.
Falha na leitura do número preserva o cadastro e a conexão verificada, sem
inventar um telefone. O timestamp da última observação fica nos settings.

O lock exige cache compartilhado para exclusão entre workers. Testes locais
de SQLite/fakes não comprovam concorrência MySQL real ou entrega do provider.
Se a criação remota perder a resposta antes de persistir o remote ID, permanece
a limitação do provisioning existente: conferir pelo identificador técnico no
provider antes de repetir, sem criar outra chave ou apagar sessões. O novo cadastro
grava `onboarding_remote_creation_uncertain` antes do IO e responde
`provisioning_uncertain` sem chamar novamente o provider até a reconciliação.
Rejeição definitiva de configuração/autenticação permite repetir a mesma tentativa.

Validar com as suítes `WhatsappConnectionIntentTest`, `WhatsappOnboardingReliabilityTest`,
`WhatsappInstanceSettingsTest`, `CompleteOnboardingTest`, `EvolutionGoWebhookTest`,
`node --test tests/js/*.test.cjs tests/js/conversation-sync.test.js` e regressão PHP
completa. Smoke autenticado/provider e publicação são etapas separadas.

## Resultado local — 26/10/2026

- PHP 8.3 / SQLite descartável: 717 testes aprovados, 4083 assertions.
- Após a normalização adicional do UUID, suíte focada: 17 testes / 110 assertions.
- JavaScript: 18 testes aprovados, incluindo 6 do modal QR.
- Pint final, lint PHP, Composer validate, build Vite e diff check aprovados.
- Não executados nesta alteração: CI Linux, concorrência com workers MySQL
  independentes, revisão visual autenticada ou pareamento/provider real.
- Ao concluir a implementação local, a branch `codex/whatsapp-connection-intent`
  ainda não tinha commit, push, PR ou deploy. Naquela etapa, produção e o worktree
  Governor não foram alterados. Publicação posterior exige autorização separada,
  CI Linux aprovado e verificação da release/health no procedimento versionado.

## Correção complementar — gerenciamento e remoção

- O onboarding lista apenas canais ativos do próprio tenant, mostra o número
  observado e reutiliza as ações da tela Canais: Preferências, Verificar,
  Reconectar e Remover. Adicionar no onboarding não retoma outra sessão.
- `DELETE /settings/whatsapp-instances/{instance}` exige permissão de gestão,
  organização proprietária, CSRF e confirmação `remove`. A operação é lógica,
  usando `is_active=false`, idempotente e auditada pelo mecanismo existente.
  Não há migration, exclusão física de registros ou reescrita de históricos.
- A confirmação informa que NÃO há logout/removal remoto nem revogação de
  credenciais no provider; um envio já em andamento não é cancelado. A sessão
  externa só pode ser encerrada por operação própria, não por esta ação.
- A remoção compartilha o lock do onboarding e recusa a operação durante uma
  conexão em andamento. Falha de auditoria reverte a transação local.
- O onboarding deixa de exibir inativas. Reconectar/polling não selecionam uma
  instância removida. A política de mensagens existente já recusa `is_active=false`.
- Callbacks autenticados por mecanismo ainda válido para uma rota inativa são
  reconhecidos sem processar mensagens/lifecycle. Credenciais recusadas continuam
  recusadas: não houve relaxamento da autenticação. Uma observação do provider
  iniciada antes da remoção não sobrescreve o estado após a desativação.
- Dados e credenciais permanecem para histórico/auditoria. Eventual restauração
  é uma reativação administrativa explícita pelos mecanismos existentes; não
  há limpeza definitiva nem reativação automática.

Validação complementar local: 726 testes PHP / 4178 assertions e 18 testes
JavaScript aprovados; Pint, lint PHP, Composer validate, build e diff check
aprovados. Branch `codex/whatsapp-instance-management`, derivada de `6e851f8`.
Ao concluir a implementação local, ainda não havia commit, push ou publicação.
Revisão visual autenticada e validação com provider real continuam separadas;
nenhum canal real foi removido nos testes. A publicação posterior, autorizada
separadamente, exige CI Linux e confirmação da release e readiness.

## Acesso assistido de configuração

O modo de suporte `configure` permite explicitamente `onboarding.whatsapp.connect`,
`onboarding.whatsapp.status` e `settings.whatsapp-instances.destroy`. Antes desta
correção, a tela de canais era acessível, mas gerar QR retornava HTTP 403 no
middleware de acesso assistido. Não foi usado wildcard nem liberado o onboarding
inteiro. As três operações continuam bloqueadas no modo somente leitura.

São preservadas a duração/revogação da sessão, identidade do operador na sessão,
auditoria por operador/usuário representado/tenant, permissões do administrador
representado, entitlement de conexão, isolamento por organização e confirmação
da remoção lógica. Isso não autoriza envios de teste, alteração de credenciais de
usuários, logout remoto nem exclusão física. A reconexão real exige pareamento no
aparelho; teste com provider fake não comprova esse pareamento.

Validação local desta correção: 738 testes PHP / 4261 assertions (12 testes
específicos de suporte / 83 assertions), 18 testes JavaScript, Pint, lint PHP,
Composer validate/platform requirements, build e diff check aprovados. O teste
de reconexão reproduziu HTTP 403 antes da alteração. Sem migrations, endpoints
novos, alteração no Governor ou publicação nesta etapa. O `npm ci` apontou quatro
alertas de dependências (dois altos e dois críticos); não houve atualização do
lockfile nem correção automática de dependências fora deste escopo.

## Meta — recuperação da autorização de canal existente

Na leitura sanitizada de 26/10/2026, o canal Meta do tenant 6 / instância 9
(final 8598, Coexistence) estava salvo como conectado, mas GET do Phone Number
ID e GET dos telefones da WABA retornaram HTTP 400, código 100/subcódigo 33.
Isso comprova recusa de acesso com a credencial armazenada, não permite concluir
isoladamente que o objeto foi excluído. Não houve POST de envio na inspeção.

Foram encontrados atalhos no controller e no serviço que devolviam o canal
`connected` sem persistir uma credencial recém-autorizada. Agora novo consentimento
consome a autorização existente e valida a lista de telefones com o token novo.
O canal é atualizado no lugar, sem renomear nem trocar telefone/modo de conexão.
Coexistence não registra o telefone nem gera PIN; renovação de canal Cloud API já
registrado preserva seu PIN e não repete o registro.

Repetição do mesmo callback concluído usa recibo persistido no onboarding:
nonce consumido, validade, fingerprint de usuário/código/conta/telefone/modo e
ID do canal do mesmo tenant. O fingerprint não guarda código/token em texto.
Não existe sucesso baseado apenas no status antigo nem replay em outro tenant.

Recusa 100/33 dos endpoints do telefone em consulta, envio ou upload marca o
canal como `error` (Precisa de atenção), com diagnóstico `meta_asset_access_denied`.
Timeouts, falhas transitórias ou erros de destinatário não recebem essa classificação.
Resposta antiga não sobrescreve credencial renovada nem altera canal removido.
O feedback de abertura, encerramento e transferência identifica corretamente
Meta/Cloud API, mantendo Evolution como provider separado.

Conversas antigas da Evolution continuam intactas. Não houve transferência de
histórico, reenvio, retry automático novo, alteração em migrations ou Governor.
Validação local: 748 testes PHP / 4306 assertions; 18 testes JavaScript; Pint,
lint, Composer validate, build e diff check aprovados. Parte do diff de Pint em
OnboardingManager é apenas formatação preexistente. Publicação e consentimento
real ainda pendentes; não considerar acesso à Meta ou entrega recuperados.

## Contexto explícito do tenant nas telas de conexão

As telas QR e Meta agora enviam `X-Organization-ID` com o tenant renderizado.
O middleware de tenancy compara esse contexto com a organização autenticada
(incluindo suporte assistido), antes de executar a operação. Divergência ou
contexto inválido retorna HTTP 409 / `organization_context_changed`, sem provider
IO nem seleção de outro tenant. O valor do cliente é somente uma asserção:
nunca escolhe a organização autorizada. Clientes legados sem esse cabeçalho
continuam sujeitos à autenticação, tenancy, RBAC e entitlements existentes.

O QR mostra explicitamente a empresa e exige confirmação dessa empresa em
requisições contextualizadas. O polling interrompe a apresentação do QR quando
detecta mudança de contexto. Foi removido o fallback do controller de canais
que selecionava a primeira organização para usuário sem organização; a rota
já possui proteção de tenancy, mantida nesta correção.

Inspeção sanitizada de 26/10 identificou tenant 6 como Felício Soluções Integradas
e tenant 7 como Escritório de Boni. Cadastros recentes de final 5079 e seus eventos
foram persistidos no tenant 6, pelo ator 7 também vinculado ao tenant 6; o canal
existente do tenant 7 tem final 4257. Não se conclui apenas disso que houve acesso
cross-tenant ou que a causa histórica foi troca de abas. A proteção implementada
cobre esse risco reproduzido em teste; não comprova titularidade de um telefone.

Não houve reatribuição dos cadastros produtivos, alteração de credenciais,
desconexão, novo pareamento, envio ou replay. Restaurar o 8598 exige confirmar um
canal desse número no tenant correto; o canal de cliente não é fallback. Corrigir
a propriedade do cadastro 5079 requer operação administrativa específica,
preservando o canal 4257 já existente e o histórico. Sem migrations, endpoints
novos ou alteração no Governor. Publicação e revisão visual ainda pendentes.

Validação local: 754 testes PHP / 4353 assertions, 21 testes JavaScript, Pint,
lint, Composer validate, build e diff check aprovados. A última leitura às
20:13 de Brasília encontrou nenhum canal ativo no tenant 6; esta correção local
não restabelece uma sessão 8598 ausente nem comprova entrega WhatsApp.
