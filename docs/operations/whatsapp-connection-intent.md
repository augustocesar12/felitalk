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
  Uma tentativa inativa não é reativada. Clientes sem `intent` e o onboarding
  inicial mantêm a retomada anterior, para compatibilidade.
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
