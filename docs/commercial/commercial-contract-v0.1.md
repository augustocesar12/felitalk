# Contrato comercial ERPRO ↔ FeliTalk — v0.1.0 (proposta Sprint 0)

Data: 11/12/2026. Referências: augustocesar12/erpro#83, augustocesar12/felitalk#104, augustocesar12/felitalk#112. Status: proposta para revisão, não representa endpoints já implementados. ERPRO mantém a versão canônica; FeliTalk mantém cópia idêntica até existir distribuição automatizada.

## ADR: fronteiras e ownership
- ERPRO: cliente comprador, catálogo, variantes, tabela e cálculo de preços, pacotes, planos comerciais, propostas, pedidos e cobrança. Estoque/reserva externa depende de confirmação do fornecedor. Não confundir comprador com cliente SaaS, ou plano de benefícios com plano de licença.
- FeliTalk: contato, conversa, oportunidade, pipeline, atribuição humana, mensagens e trilha de atendimento. Referências externas são projeções, não cadastros comerciais paralelos. Módulo de Oportunidades é candidato a CRM principal, condicionado a F00; CRM legado preservado. 
- n8n: consumidor de eventos e orquestrador opcional, não autoridade de preço, pagamento, reserva ou mensagem. Envio somente via pipeline outbound FeliTalk. FeliTalk Serviços, ERPRO Food e ERPRO Fiscal são produtos independentes fora do escopo.
- Ambos funcionam autonomamente; não compartilhar banco nem sessão. Falha na API comercial não bloqueia WhatsApp/CRM básico.

## Identidade e autorização
Mapeamento explícito e auditável (organization_id FeliTalk, tenant_id ERPRO, estabelecimento operacional autorizado, integration_application_id), provisionado por administrador. IDs de estabelecimento reais não podem ser inferidos de simulador_empresa_id. Se não existir entidade de estabelecimento operacional adequada, decidir modelagem em E02 antes de liberar escopo multiestabelecimento. Credenciais técnicas de menor privilégio, vinculadas ao mapping, rotacionáveis/revogáveis; não aceitar tenant ou organização arbitrários de payload/header. Autorizar cada objeto, inclusive relações, antes de leitura/escrita; validar licença e entitlement nos dois lados, negar por padrão. Reaproveitar infraestrutura autenticada existente somente após avaliar escopos. Proposta de scopes: commercial:clients:read/write, commercial:catalog:read, commercial:quotes:read/write, commercial:orders:read/write, commercial:payments:read. FeliTalk mantém scopes existentes de mensagens/CRM; nenhuma concessão automática de entitlement.

Vínculo (organization, contact, mapping, erpro_client_id), único e versionado; muitos contatos podem pertencer ao mesmo comprador. Busca por telefone/email normalizados sugere candidatos, não mescla automaticamente. CPF opcional para qualificação, coleta apenas quando necessária. Não promover lead automaticamente a cliente SaaS. Referência de oportunidade com namespace de origem (legacy_crm ou opportunities), nunca assumir IDs equivalentes.

## Operações candidatas ERPRO
Prefixo /api/integrations/commercial/v1. Contrato incremental, nenhum endpoint fica disponível antes de implementação e teste.
| Método e caminho | Escopo | Resultado |
|---|---|---|
| GET /capabilities | token válido | versão, capabilities autorizadas e contexto opaco |
| GET /clients?search=...&cursor=... | clients:read | lista paginada, dados mínimos |
| POST /clients | clients:write | cliente criado ou erro de conflito para revisão |
| GET /catalog?search=...&cursor=... | catalog:read | itens, variantes e unidades ativos |
| POST /pricing/preview | catalog:read | cálculo estimativo, regras e prazo |
| POST /quotes | quotes:write | proposta versionada, preço calculado no servidor |
| GET /quotes/{id} | quotes:read | estado, versão, total e validade |
| POST /quotes/{id}/accept | quotes:write | aceite da versão especificada |
| POST /orders | orders:write | pedido a partir de proposta aceita, uma conversão por versão elegível |
| GET /orders/{id} | orders:read | status comercial e resumo financeiro autorizado |

Preço em inteiro de centavos BRL no wire, quantidades decimais como strings com unidade e limites documentados, datas de utilização YYYY-MM-DD, instantes UTC RFC3339; sem floats monetários. Preço preview não garante disponibilidade. Cliente não fornece preço autoritativo. Snapshot por versão da proposta (itens, preço, descontos, regra, condições, validade). Aceite exige expected_version; expirada ou concorrência retorna 409. Pedido e pagamento são estados distintos. Nenhuma confirmação por mensagem do cliente.

## Confiabilidade e erros
X-Correlation-ID gerado/propagado; Idempotency-Key obrigatório em mutações, escopo aplicação/mapping/operação, hash canônico do payload e resultado persistido atomicamente. Mesmo payload retorna resultado anterior, divergente 409; retry após timeout com mesma chave; consulta de status antes de novo efeito financeiro. Cursor opaco, limites e no-store para dados pessoais. Erro padrão {code,message,correlation_id,details?}; 401 credencial, 403 entitlement/escopo, 404 objeto inexistente ou fora do contexto sem revelar sua existência, 409 conflito/idempotência, 422 validação, 429 limite, 503 indisponível. Retry com backoff e jitter para 429/503/timeouts, sem repetir erro permanente.

## Eventos propostos
ERPRO: commercial.quote.created/accepted/expired, commercial.order.created/status_changed, commercial.payment.status_changed; P2 reservation.status_changed e voucher.issued. FeliTalk: aproveitar eventos atuais após identificar origem do ID; não mudar sem versionamento. Envelope: event_id (UUID), type, schema_version, occurred_at, correlation_id, mapping_id (opaco), aggregate_type, aggregate_id (string), aggregate_version (monotônico), data (mínimo necessário). Outbox transacional, assinatura HMAC do corpo bruto + timestamp, janela anti-replay, secret por integração, inbox unique(event_id, mapping), dedup e atualização somente por versão maior. Evento fora de ordem pode disparar leitura de estado atual. Sem segredos/CPF/teor de conversa no payload de eventos comerciais. Retentativas limitadas e fila de falhas com reprocessamento auditável.

## Mapeamento de estados candidato
Proposta draft/sent/accepted/expired/cancelled; pedido pending/confirmed/cancelled/fulfilled; pagamento pending/confirmed/failed/refunded/partially_paid (mapeamento a Charge real antes de E07). Confirmação financeira por gateway autenticado/reconciliado ou baixa manual autorizada e auditada; sem dupla cobrança no FeliTalk. Funil conversacional não é fonte de verdade financeira; transições comerciais não alteram automaticamente funis customizados sem regra explícita.

## Gates e testes de contrato
1. Token A não lê/muta cliente, catálogo, proposta, pedido ou relações de B; simulação não contamina operação real.
2. Licença/entitlement revogado impede novas operações; indisponibilidade comercial não derruba atendimento. Viewer não executa mutação.
3. Idempotência concorrente, payload divergente, timeout antes/depois de commit, duplicidade e evento fora de ordem.
4. Centavos, arredondamento, vigência e versão de proposta preservados; não confiar em preço vindo de IA/n8n.
5. CRM legado e novo não se confundem; preservar dados e referências. Recuperação #112 homologada antes de F02–F05 e automações CRM.
6. n8n em shadow antes de ativação; #85 validada, precedência humana, deduplicação, cooldown, opt-out e templates oficiais quando aplicável.
7. Contratos sintéticos e mocks em ambos; validação E2E e aprovação antes de deploy. S1 clientes/catálogo; S2 preço/pacote; S3 proposta/pedido; S4 eventos/vertical; S5 piloto.

## Decisões pendentes de revisão
Modelo de estabelecimento real; mecanismo final de autenticação/credenciais; catálogo de entitlement e escopo de licença; migração entre CRMs; políticas de arredondamento/precedência; estados financeiros e contrato OpenAPI final por etapa; disponibilidade de APIs de fornecedores e licenciamento n8n. Não são recursos já implementados.
