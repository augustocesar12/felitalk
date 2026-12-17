# Catálogo IA — FeliTalk Agendamentos Shared 1.12.0

## Contrato

O GET existente `/api/v1/automation/shared-guided/conversations/{conversation}/context` usa o mesmo Bearer e X-FeliTalk-Event-Grant. O catálogo só é consultado para empresa habilitada, contexto autorizado e etapa pertinente. Retorna `ai_catalog_enabled`, `service_catalog` (id, name, description) e `group_step`. Sem catálogo ou em erro da consulta, o interpretador determinístico continua. Catálogos acima de 150 itens não são enviados parcialmente.

O n8n sugere IDs em `interpretation.entities.catalog_service_ids`. O backend reconsulta o ERPRO para validar todos os IDs, sem aceitar nomes inventados. O fluxo individual mostra o menu completo com uma sugestão quando não houve correspondência determinística; o grupo pergunta se pode considerar os serviços sugeridos para o beneficiário atual. Não há reserva pela IA. A proposta de grupo inicial segue a lógica já vigente; a resolução semântica de cada beneficiário ocorre na etapa service.

## Instalação

1. Aprovar os PRs de consulta durante agendamento (#150) e catálogo IA e fazer deploy do FeliTalk.
2. Exportar o workflow ativo como backup; importar o JSON 1.12.0 como inativo. Revisar o endereço do FeliTalk e associar as credenciais existentes nos quatro HTTP Request (Resolve Signed Event, Future Context API, Future Structured API, Operational Guided Turn), e a credencial OpenAI no AI Context Interpreter. Validar o modelo que está disponível na sua conta. Não há secrets no JSON.
3. O webhook mantém o mesmo path. Não publicar duas versões com o mesmo path; ao substituir, manter a URL de produção já cadastrada. Não alterar modo shadow/operational enquanto testa apenas interpretação.
4. Ativar o recurso somente no tenant piloto (exemplo 10), sem modificar o tenant 6:

```bash
sudo -u www bash deployment/php83-exec.sh artisan tinker --execute='
$org = \App\Models\Organization::findOrFail(10);
$settings = $org->settings ?? [];
data_set($settings, "services_automation.ai_catalog_enabled", true);
$org->settings = $settings;
$org->save();
dump(data_get($org->fresh()->settings, "services_automation.ai_catalog_enabled"));
'
```

5. Em homologação, testar mensagem real com expressão equivalente ao nome/descrição de um serviço cadastrado. Esperar `shadow_validated` HTTP 200 (saída Return Homologation Result). Em operacional, testar com conta própria e confirmar somente depois de verificar a sugestão.
6. Testar serviço inexistente, nomes similares, vários serviços para o mesmo beneficiário, consulta de catálogo no meio do grupo, resposta numérica e caminho ATENDENTE. Não confirmar reservas de cliente real no piloto.

Rollback: definir a mesma flag como false e restaurar workflow anterior se necessário. Nenhum schema novo.

## Limites

A IA não decide horários, profissionais, preço, identidade nem confirmação de reserva. Não há edição de alias no painel nesta etapa; a descrição cadastrada no ERPRO ajuda a interpretação. Sem configuração explícita, o comportamento anterior permanece.
