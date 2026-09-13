# Cobrança, faturamento e planos do FeliTalk

> O recebimento de assinaturas via PIX Asaas ou PagBank já está implementado. Asaas é o padrão recomendado e PagBank permanece para compatibilidade. Os valores continuam sendo hipóteses comerciais para validação; emissão de NFS-e da própria plataforma, cartão recorrente, boleto e cobrança automática de excedentes ainda exigem definição comercial/fiscal.

## 1. Princípio de cobrança

Recomenda-se um modelo híbrido:

```text
mensalidade do plano
+ quantidades adicionais contratadas
+ consumo variável excedente
+ serviços de implantação ou desenvolvimento
+ repasse de terceiros, quando aplicável
```

Não misturar em uma única franquia custos com comportamentos diferentes. WhatsApp oficial, n8n hospedado, IA e armazenamento devem ser medidos separadamente, mesmo quando parte do consumo estiver incluída no plano.

O n8n cobra seus planos principalmente por execuções completas de workflow, e não por quantidade de etapas. Essa referência reforça que o FeliTalk deve medir **eventos de automação entregues** ou **execuções iniciadas**, uma unidade compreensível e auditável. Fonte: [n8n Pricing](https://n8n.io/pricing/).

Custos de IA devem considerar tokens de entrada, entrada em cache e saída, pois podem ter preços diferentes. Fonte: [OpenAI — Understanding tokens and pricing](https://help.openai.com/en/articles/4936856-w).

Na Plataforma WhatsApp, mensagens iniciadas pela empresa dependem de templates aprovados e regras/preços aplicáveis; respostas livres ficam restritas à janela de atendimento de 24 horas. Esses valores devem ser repassados ou provisionados separadamente da licença do FeliTalk. Fonte: [Política de Mensagens do WhatsApp Business](https://business.whatsapp.com/policy/preview?lang=pt_BR).

## 2. Unidade comercial recomendada

| Item | Como cobrar |
|---|---|
| Plataforma | Mensalidade fixa por empresa. |
| Usuários | Franquia por plano + valor por usuário adicional ativo. |
| Canais WhatsApp | Franquia por plano + valor por canal adicional. |
| Automação | Eventos entregues ao n8n por mês, não tentativas técnicas. |
| IA | Créditos internos convertidos do custo real de tokens/áudio/OCR, com margem. |
| Armazenamento | GB incluídos + pacote adicional. |
| Mensagens oficiais Meta | Repasse discriminado ou pagamento direto pelo cliente à Meta/BSP. |
| Implantação | Cobrança única por complexidade. |
| Workflow personalizado | Projeto fechado ou banco mensal de horas. |
| SLA premium | Adicional mensal ou exclusivo do Enterprise. |

Tentativas automáticas do mesmo `event_id` não devem consumir novamente a franquia. Reprocessamento manual também não deve cobrar outro evento se mantiver o mesmo `event_id`.

## 3. Grade inicial de planos

### Essencial — hipótese de R$ 349/mês

Para operações pequenas que precisam organizar atendimento.

- 5 usuários;
- 1 canal WhatsApp;
- atendimentos, contatos e CRM básico;
- anexos, respostas rápidas e templates;
- horário de atendimento, SLA e relatórios essenciais;
- LGPD e privacidade;
- 5 GB de armazenamento;
- sem motor n8n externo;
- suporte em horário comercial.

### Pro — hipótese de R$ 799/mês

Para equipes com gestão, múltiplas filas e inteligência.

- tudo do Essencial;
- 15 usuários;
- 3 canais WhatsApp;
- hierarquia de departamentos;
- relatórios avançados e auditoria;
- busca inteligente;
- franquia inicial de IA;
- automações internas de CRM;
- 20 GB de armazenamento;
- suporte prioritário.

### Automation — hipótese de R$ 1.490/mês

Para clientes que usam n8n como parte do processo operacional.

- tudo do Pro;
- API e webhooks assinados;
- até 3 workflows publicados;
- ambientes de homologação e produção;
- 10.000 eventos externos entregues/mês;
- histórico, testes, reprocessamento e fallback automático;
- credenciais por IP e expiração;
- monitoramento e alertas;
- uma revisão mensal de saúde da automação;
- 30 GB de armazenamento.

O plano não deve incluir automaticamente a licença comercial do n8n. Há edições Cloud e self-hosted com condições e limites próprios. A proposta deve declarar se o n8n é do cliente, hospedado pela FeliTalk ou contratado separadamente.

### Enterprise — a partir de R$ 2.990/mês

- limites negociados;
- múltiplas unidades/empresas;
- SLA contratual;
- ambientes e workflows adicionais;
- SSO e requisitos de governança, quando implementados;
- retenção e auditoria estendidas;
- integração e implantação sob projeto;
- atendimento e acompanhamento dedicados.

## 4. Adicionais sugeridos

| Adicional | Hipótese inicial |
|---|---:|
| Usuário adicional Essencial | R$ 49/mês |
| Usuário adicional Pro/Automation | R$ 69/mês |
| Canal WhatsApp adicional | R$ 149/mês + custos do provedor |
| 10.000 eventos adicionais | R$ 240/mês |
| 10 GB de armazenamento | R$ 59/mês |
| Pacote de IA | custo real convertido para reais + margem mínima de 50% |
| Workflow adicional gerenciado | R$ 190/mês, além da implantação |
| Implantação Essencial | a partir de R$ 990 |
| Implantação Pro | a partir de R$ 2.490 |
| Implantação Automation | a partir de R$ 4.900 |
| Desenvolvimento personalizado | orçamento fechado ou hora técnica |

Aplicar desconto anual entre 10% e 15% somente quando houver pagamento antecipado ou compromisso anual com regras claras de cancelamento.

## 5. O que conta como consumo

### Automação

Contar uma unidade quando um novo `event_id` receber a primeira resposta 2xx do receptor de produção. Não contar:

- teste `automation.test`;
- tentativa repetida do mesmo evento;
- receptor de homologação;
- entrega cancelada antes do primeiro sucesso;
- evento interno que não sai do FeliTalk.

### Usuários

Usar o maior número de usuários ativos no ciclo ou cobrança proporcional por inclusão. Evitar média mensal, pois é difícil de explicar e permite manipulação.

### Canais

Cobrar canais ativos ou provisionados no ciclo. Um canal desativado continua faturável até o final do período, salvo política comercial diferente.

### IA

Registrar por organização:

- fornecedor e modelo;
- tokens de entrada, cache e saída;
- minutos de áudio;
- páginas/imagens processadas;
- custo em moeda de origem;
- câmbio utilizado;
- custo convertido e créditos debitados.

## 6. Arquitetura implementada para faturamento

O FeliTalk mantém um cadastro próprio e isolado de gateway, planos, assinaturas e faturas. Ele não reutiliza as credenciais financeiras que cada empresa configura para cobrar seus próprios consumidores.

Fluxo implementado:

```text
Super Admin vincula empresa e plano
→ Super Admin emite uma cobrança PIX
→ Asaas (recomendado) ou PagBank devolve o código copia e cola
→ cliente acessa um link temporário assinado e paga
→ webhook autenticado confirma o pagamento
→ fatura e assinatura são atualizadas de forma idempotente
→ plano e recursos locais da empresa são aplicados
→ renovação gera a próxima cobrança perto do fim da vigência
```

Quando existir uma `OrganizationLicense` vinculada, o ERPro continua sendo a autoridade dos recursos liberados e o pagamento local não sobrescreve a licença. Sem licença ERPro, o plano pago é aplicado ao cadastro local da empresa.

O contrato de licença pode evoluir para retornar, além de módulos:

```json
{
  "billing_status": "active",
  "plan": "automation",
  "cycle_started_at": "2026-09-01T00:00:00Z",
  "cycle_ends_at": "2026-10-01T00:00:00Z",
  "grace_until": null,
  "limits": {
    "active_users": 15,
    "whatsapp_channels": 3,
    "automation_events": 10000,
    "storage_gb": 30,
    "ai_credits": 1000,
    "published_workflows": 3
  }
}
```

Hoje o contrato documentado retorna módulos, mas não limites numéricos. Esses limites precisam ser implementados antes de bloquear uso ou faturar excedentes automaticamente. A operação detalhada do pagamento está em `docs/commercial/integracao-pagamento-assinaturas.md`.

## 7. Estados financeiros

| Estado | Comportamento recomendado |
|---|---|
| `trial` | Uso limitado, sem cobrança, com data final explícita. |
| `active` | Operação normal. |
| `past_due` | Avisos e tentativas de cobrança; não interromper atendimento imediatamente. |
| `grace` | Período de tolerância com data final visível. |
| `suspended` | Bloquear novas automações/saídas, preservando acesso a dados e recebimento conforme política. |
| `cancelled` | Não renovar; manter exportação e retenção contratual. |

Nunca desligar abruptamente o recebimento de mensagens por inadimplência. O comportamento mais seguro é impedir novos efeitos pagos, manter dados e oferecer regularização/exportação durante o prazo contratual.

## 8. Fatura e transparência

A fatura deve separar:

- plano e período;
- usuários adicionais;
- canais adicionais;
- eventos de automação incluídos, usados e excedentes;
- créditos de IA;
- armazenamento;
- serviços profissionais;
- repasses de WhatsApp/n8n, se existirem;
- descontos, impostos e total.

Disponibilizar memória de cálculo exportável. Para automações, não expor conteúdo das mensagens: apenas data, `event_id`, tipo, cliente, status faturável e quantidade agregada.

## 9. Regras comerciais a decidir antes de publicar a oferta

1. O n8n será hospedado pela FeliTalk, pelo cliente ou haverá as duas modalidades?
2. O custo oficial do WhatsApp será pago diretamente pelo cliente ou repassado na fatura?
3. Qual é o perfil inicial: escolas pequenas, grupos educacionais ou empresas em geral?
4. Qual margem bruta mínima deve ser preservada?
5. Haverá teste gratuito? Por quantos dias e com quais limites?
6. Cobrança será antecipada para mensalidade e posterior para excedentes?
7. Qual prazo de tolerância por inadimplência?
8. Quem emite NFS-e e em qual município/regime tributário?
9. Haverá implantação obrigatória nos planos com automação?
10. Workflows personalizados pertencem ao cliente, à FeliTalk ou são licenciados?

## 10. Próximas implementações de billing

1. Integrar emissão de NFS-e conforme município e regime tributário.
2. Adicionar cartão recorrente/tokenizado e boleto, se fizerem parte da oferta.
3. Criar medidores duráveis por organização e ciclo.
4. Registrar a primeira entrega bem-sucedida de cada `event_id` como consumo faturável.
5. Receber e aplicar limites numéricos do ERPro ou do plano local.
6. Exibir uso, franquia e projeção no Super Admin e no cliente.
7. Alertar em 70%, 90% e 100% da franquia.
8. Definir política de excedente: continuar e cobrar, limitar ou exigir upgrade.
9. Gerar memória de cálculo e conciliar cobrança, pagamento e NFS-e.

Minha recomendação é **continuar e cobrar excedente**, com alertas prévios, para mensagens e automações. Bloqueio automático em atendimento pode causar dano operacional maior que o excedente. Limites duros devem ficar reservados a abuso, segurança ou acordo contratual explícito.
