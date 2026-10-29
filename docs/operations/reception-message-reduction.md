# Redução de mensagens redundantes na recepção

## Diagnóstico

O Governor trata duplicação, precedência humana e cooldown; não identifica por
semântica se dois textos diferentes são dispensáveis. O processador já retorna
quando o menu de departamentos ou fluxo interno atende a entrada, evitando
menu + auto-reply no mesmo inbound. Sua ordem global foi preservada.

O produtor de seleção, porém, enviava confirmação padrão, mensagem inicial do
setor e eventualmente menu comercial para a mesma escolha. O cooldown legado
já considera mensagens de department_selection, impedindo nova saudação imediata;
após expirar, a saudação podia reaparecer na mesma conversa já recepcionada.

## Mudança e limites

Configuração por instância `reduce_redundant_reception_messages`, normalizada por
AutomationSettingsService e editável no formulário existente. Padrão false;
atualizações antigas que omitem o campo preservam o valor salvo. O controller
mantém autorização e isolamento tenant existentes. Nenhuma migration ou endpoint
novo, integração paralela ou alteração de licenciamento.

Quando ativada:

- Confirmação externa **padrão** é omitida se há mensagem inicial do setor ou
  prompt comercial/eventos. Sem substituto, a confirmação permanece.
- Confirmação interna padrão é omitida se há mensagem inicial do setor.
- Confirmações personalizadas e mensagens iniciais configuradas são preservadas.
- Auto-reply não reaparece após uma seleção de departamento no ciclo atual,
  mesmo depois do cooldown. A última conversation.reopened delimita o ciclo
  por ID de evento; eventos anteriores não bloqueiam uma nova recepção.
- Intenções pendentes ou com delivery_uncertain não são substituídas por
  confirmação/saudação de fallback. Recuperação continua no pipeline canônico.

Menu dinâmico, feedback de escolha inválida, comprovantes, cobrança, notificações
de chamados e atalhos não foram removidos. Fluxos de vendas/eventos continuam
pelos serviços existentes. Esta opção não desliga mensagem de encerramento: o
encerramento silencioso do 8598 permanece em sua configuração própria.
Não há agregação de mensagens, atendimento progressivo ou motor n8n novo.

## Evidência local

878 testes PHP descobertos: 872 aprovados, seis opt-in MySQL não executados,
4.991 assertions. Foram incluídos sete casos na suíte de recepção e um caso de
configuração; a suíte completa inclui a correção complementar de ações de ciclo
de vida do commit anterior. Os 25 testes JavaScript, Pint, lint PHP, Composer
validate, build e diff check passaram.

Provider fake comprova, em OFF/SHADOW/ENFORCE: menu + confirmação padrão +
mensagem do setor (3) passa a menu + mensagem do setor (2). Uma nova saudação
após 361 minutos passa de uma para zero no mesmo ciclo com a opção ativa.
Testes adicionais cobrem fallback sem substituto, confirmação personalizada,
prioridade dos serviços comerciais/eventos, atendimento interno, isolamento de
configuração por tenant, persistência de boolean, campo omitido, reabertura,
intenção pendente e resultado incerto sem alteração/reenvio do original.
As chamadas comerciais são verificadas por mocks; sua entrega real não foi
executada. A regressão dos serviços comerciais existentes passou na suíte completa.
Não houve ensaio novo com workers MySQL concorrentes, CI Linux desta revisão,
validação visual ou envio real nesta etapa; os mecanismos de claim/idempotência
não foram alterados.

## Publicação futura

Produção não foi alterada nesta etapa. Publicar o commit testado pelo mecanismo
versionado após CI Linux e gates operacionais aplicáveis; manter o encerramento
silencioso e os escopos atuais do Governor. Ativar a opção somente na instância
12/organização 6 (8598), com auditoria, e conferir as outras instâncias sem mudança.
Depois correlacionar um ciclo real e contar os envios, incluindo setor simples,
seleção inválida, encaminhamento humano e recursos comerciais realmente em uso.
Rollback comportamental: desativar somente esta opção. Isso não reenvia mensagens
suprimidas e não autoriza retry de resultados incertos.
