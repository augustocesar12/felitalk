# FeliTalk Agendamentos 1.9.6 — Conversational V2

O candidato `FeliTalk_Agendamentos_Candidate_1.9.6_Conversational_V2.json` substitui a observação passiva das preferências temporais por um primeiro percurso operacional estruturado e retomável.

SHA-256: `AAAA191E8475DC29421BC004CE3DB1CA3F6059667C783AC5ABA0914790C55CCB`.

## Entrega desta fase

- preserva até três alternativas temporais interpretadas;
- envia a interpretação validada ao backend operacional;
- persiste as preferências temporais interpretadas na ordem informada;
- consulta a disponibilidade real do ERPRO para serviço e profissionais elegíveis;
- oferece no máximo três horários concretos da primeira preferência disponível;
- aceita `OUTRA OPÇÃO` para consultar a preferência seguinte;
- aceita escolha ordinal somente sobre os horários efetivamente apresentados;
- retoma serviço, profissional, data e horário sem voltar ao menu inicial;
- filtra horários por período e limite mínimo, máximo ou exato;
- mantém confirmação e criação da reserva no backend;
- continua usando intenção outbound idempotente e Message Governor.

Exemplo validado:

```text
Cliente: Quero cortar o cabelo e fazer a barba na segunda de tarde após as 14h ou na terça de manhã até as 10h.

Bot: Tenho estes horários para Segunda (07/12), à tarde, após 14:00:
1. 14:00 com Lucas
2. 14:30 com Marina
3. 15:00 com Marina
Se nenhum servir, responda OUTRA OPÇÃO para consultar a próxima preferência.
Responda com o número do horário ou ATENDENTE.
```

Ao responder `OUTRA OPÇÃO`, o backend consulta terça-feira de manhã até 10h e oferece até três horários reais. Se a primeira preferência não possuir disponibilidade, a consulta avança automaticamente para a seguinte. Ao escolher um número, o contexto preserva o `starts_at`, a data e o profissional daquela oferta para a confirmação.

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

Esta fase cobre alternativas temporais, disponibilidade real e retomada contextual. Alteração de intenção em qualquer etapa, consulta de preços antes da confirmação e administração de reservas existentes continuam como incrementos seguintes do V2.
