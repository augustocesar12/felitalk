# FeliTalk Agendamentos 1.9.6 — Conversational V2

O candidato `FeliTalk_Agendamentos_Candidate_1.9.6_Conversational_V2.json` substitui a observação passiva das preferências temporais por um primeiro percurso operacional estruturado e retomável.

SHA-256: `AAAA191E8475DC29421BC004CE3DB1CA3F6059667C783AC5ABA0914790C55CCB`.

## Entrega desta fase

- preserva até três alternativas temporais interpretadas;
- envia a interpretação validada ao backend operacional;
- persiste exatamente as alternativas apresentadas ao cliente;
- introduz o estágio `date_alternative`;
- aceita escolha ordinal somente sobre a oferta vigente;
- retoma serviço e profissional sem voltar ao menu inicial;
- filtra horários por período e limite mínimo, máximo ou exato;
- mantém confirmação e criação da reserva no backend;
- continua usando intenção outbound idempotente e Message Governor.

Exemplo validado:

```text
Cliente: Quero cortar o cabelo e fazer a barba na segunda de tarde após as 14h ou na terça de manhã até as 10h.

Bot: Entendi que você quer cabelo e barba. Encontrei mais de uma opção. Qual você prefere?
1. Segunda (07/12), à tarde, após 14:00
2. Terça (01/12), de manhã, até 10:00
Responda com o número da opção ou ATENDENTE.
```

Ao responder `1`, o contexto preserva `2026-12-07`, `afternoon`, `14:00` e `after`. Após a escolha do profissional, horários anteriores às 14h não são oferecidos.

## Segurança e compatibilidade

- workflow novo, isolado e `active=false`;
- `enable_operational_bridge=false` por padrão;
- restrição à organização 6 preservada;
- fixtures sintéticas não alcançam o endpoint operacional;
- HMAC, contexto, aplicação, entitlement, handoff e precedência humana preservados;
- nenhuma chamada direta a Meta ou Evolution;
- nenhuma migration;
- referências de credenciais preservadas.

## Limites restantes

Esta fase cobre alternativas temporais e retomada contextual. Seleção conversacional de profissional flexível, alteração de intenção em qualquer etapa, consulta de preços antes da confirmação e administração de reservas existentes continuam como incrementos seguintes do V2.
