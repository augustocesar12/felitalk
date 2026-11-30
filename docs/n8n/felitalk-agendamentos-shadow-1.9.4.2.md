# FeliTalk Agendamentos 1.9.4.2 — shadow

O candidato `FeliTalk_Agendamentos_Candidate_1.9.4.2_Shadow.json` preserva integralmente o 1.9.4.1 e adiciona correções conversacionais verificadas por corpus local.

SHA-256: `AA31F1BF210AEC4702F31C412B8AB0D2875F4AA38649F29CF5F4151155E2E36F`.

## Alterações

- reconhece `Pode ser o segundo`, `Quero o terceiro` e equivalentes somente quando a frase inteira representa uma escolha;
- não interpreta `segunda` usada como dia da semana como segunda opção;
- reconhece `Pode sim`, `Fechado, pode agendar` e `Beleza, pode agendar` como candidatos de confirmação somente na etapa `confirm`;
- preserva cancelamento explícito durante a confirmação;
- diferencia profissional nomeado flexível de escolha irrestrita por outro profissional;
- mantém a proteção contra mistura de datas, períodos e horários pertencentes a alternativas diferentes;
- mantém os três gates desabilitados por padrão e não executa envio ou mutação operacional.

## Corpus automatizado

O corpus está em `tests/fixtures/guided-scheduling-shadow-corpus.json` e é executado por:

```bash
node --test tests/js/guided-scheduling-shadow.test.js
```

Os casos cobrem saudação, serviço com data relativa e período, preferência flexível, alternativas temporais, escolha ordinal, dia da semana, confirmações naturais, troca de profissional, cancelamento e handoff humano.

## Requisito FeliTalk

O teste do receptor precisa enviar `X-FeliTalk-Signature-Version: v1`. A correção está em `AutomationOperationsService` e possui regressão em `EventEngineTest`.

## Homologação

Importar como workflow novo, preservar o 1.9.4.1, confirmar as quatro credenciais e manter o 1.9.4.2 sem publicação até validar o Manual Test. Depois, publicar apenas para disponibilizar seu webhook isolado e associá-lo ao receptor de homologação da organização 6.

O workflow 1.9.3 continua responsável pelo atendimento atual. O 1.9.4.2 permanece shadow: não envia mensagem, não cria reserva e não altera contexto.
