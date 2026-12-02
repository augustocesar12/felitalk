# FeliTalk Serviços 1.9.7 — datas e ações interativas

## Escopo

Este incremento mantém o n8n como orquestrador e concentra no FeliTalk a
validação do estado conversacional, a composição das ações e o envio pelo
provider do canal.

Não há alteração de endpoint nem migration. O workflow 1.9.6 continua enviando
o mesmo contrato estruturado para o atendimento guiado.

## Respostas de data

Quando o contexto está na etapa `date`, o backend aceita:

- dia isolado (`3`), resolvido para a próxima ocorrência futura do dia;
- data curta (`02/12`);
- data completa (`02/12/2026`);
- `hoje`, `amanhã` e `depois de amanhã`;
- dia da semana com ou sem `-feira`, por exemplo `quinta` e `quinta-feira`.

Um número isolado só é interpretado como dia na etapa `date`. Em serviço,
profissional e horário ele continua sendo uma escolha da lista vigente.

## Botões

O payload persistido da mensagem contém uma representação neutra:

```json
{
  "interactive": {
    "type": "quick_reply",
    "body": "Qual data você prefere?",
    "options": [
      {"id": "guided:date:3:today", "title": "Hoje"},
      {"id": "guided:date:3:tomorrow", "title": "Amanhã"},
      {"id": "guided:date:3:day-after-tomorrow", "title": "Depois de amanhã"}
    ]
  }
}
```

O ID inclui etapa e versão. Respostas de uma oferta antiga não são aplicadas a
uma oferta nova.

- Meta Cloud API: mensagem interativa do tipo `button`, com no máximo três
  respostas rápidas.
- Evolution Go nativo: `POST /send/button`.
- Evolution legado: `POST /message/sendButtons/{instance}`; respostas 400,
  404, 405 ou 422 usam o texto já persistido como fallback.

No Evolution, `settings.interactive_buttons_enabled=false` desabilita o
transporte interativo para uma instância incompatível. A ausência da opção
mantém os botões habilitados.

## Eventos de clique

O ID e o título do clique são normalizados em
`message.payload.interactive_reply`. São aceitos os formatos de
`button_reply`/`list_reply` da Meta e `ButtonClick`/respostas interativas do
Evolution.

## Homologação operacional

Antes de liberar para outros tenants:

1. testar três botões em um canal Meta dentro da janela de atendimento;
2. testar `ButtonClick` na versão Evolution Go instalada;
3. confirmar que o webhook do provider entrega o ID original do botão;
4. testar um clique antigo depois de uma nova oferta;
5. manter o texto numerado como alternativa para clientes sem suporte ao
   componente interativo.

