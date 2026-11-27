# FeliTalk Agendamentos 1.9.3 — candidato n8n

O arquivo `FeliTalk_Agendamentos_Candidate_1.9.3.json` é importável e permanece inativo. Ele não substitui nem ativa o workflow vigente automaticamente.

## Credenciais preservadas

O export mantém as referências originais por ID e nome:

- `Crypto account 2` (`crypto`): valida o HMAC do receptor FeliTalk.
- `OpenAI account` (`openAiApi`): classificador de intenção, usado somente quando as regras locais não resolvem a mensagem.
- `Bearer Auth account` (`httpBearerAuth`): autentica a chamada ao endpoint governado do FeliTalk.

O n8n não exporta os valores secretos dessas credenciais. Ao importar na mesma instância, os IDs normalmente são reassociados. Em outra instância, abra cada nó com alerta de credencial e selecione ou crie a credencial equivalente. Não cole segredos no JSON.

## Alterações do candidato

- remove a exceção fixa da organização 6;
- mantém validação de timestamp, event ID e HMAC, com comparação em tempo constante;
- responde ao webhook somente após o DAG terminar;
- trata saudação e linguagem natural de agenda como entrada do atendimento guiado;
- corrige `unknown` e impede ciclo de classificação por IA;
- envia `event_id`, `organization_id`, `conversation_id`, `message_id`, `execution_id` e `Idempotency-Key` ao FeliTalk;
- distingue resultado processado, ignorado e bloqueado;
- transforma HTTP 429/5xx em falha retentável, sem repetir silenciosamente mutações com resultado desconhecido;
- preserva o handoff humano e não ativa o Conversational V2.1.

## Importação segura

1. Faça backup/export do workflow vigente.
2. Importe o candidato como novo workflow e mantenha `Inactive`.
3. Confira as três credenciais em seus respectivos nós.
4. Configure um receptor de homologação para o novo path somente depois de validar HMAC e Bearer.
5. Execute payloads sintéticos e confirme os resultados estruturados.
6. Não mantenha simultaneamente dois receptores ativos para o mesmo evento/tenant.

Este candidato recebeu validação estrutural local com 12 fixtures. A máquina não possui runtime n8n local; a primeira execução será acompanhada na instância autorizada e continuará limitada à organização 6.
