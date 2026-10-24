# G0.3 — runbook preparado para publicação direta

Este documento prepara a futura G0.4. Nenhum comando operacional abaixo foi executado em produção na G0.3. Não há staging integrado por decisão do usuário. Autorizar a preparação não autoriza publicação, push, PR, merge ou ativação. Usar somente artefato do SHA testado; nunca FTP, bootstrap-cutover novamente ou árvore mutável antiga. Referências: `production-baseline.md`, `restore-drill-2026-09-24.md`, relatórios G0.1–G0.2-E e `deployment/deploy-release.sh`.

## Gates antes da janela

1. Congelar SHA exato, diff, checksums e resultado de CI/Linux. A main remota deve ser conferida novamente; se evoluir após `c53cfe7f686295b3263faff3def5b92e68762c27`, reconciliar e retestar antes de publicar. O workflow de main publica automaticamente após push; **não fazer merge/push para obter apenas testes**. Preparar gate humano no ambiente Prod ou executar a janela controlada com artefato revisado, sem disparar o job automático simultaneamente.
2. Confirmar PHP-FPM/CLI 8.3, Composer lock, Redis/cache compartilhado, RabbitMQ, conexões `QUEUE_CONNECTION` e `EVENT_ENGINE_CONNECTION`, storage compartilhado e todos os consumidores. Não mudar EVENT_ENGINE_ENABLED para desligar o Governor.
3. Obter backup pré-deploy cifrado de banco/storage/configuração, checksum, retenção e possibilidade de restore isolado. O último relatório versionado é de 24/09 e não comprova backup atual. Nenhuma restauração de banco será automática no rollback.
4. Conferir migrations aplicadas. As duas migrations novas são `2026_10_07_000001` e `000002`, nessa ordem. Estimar tamanho real de conversation_messages, espaço para ALTER/índices, transações abertas e janela de metadata lock. Sem espaço/backup/limite de espera aprovado, NO-GO. Não usar tempo local como previsão de produção.
5. Auditar configurações persistidas e tetos de env, sem exportar settings completos. Publicação inicial: `MESSAGE_GOVERNOR_ENABLED=false`, `MESSAGE_GOVERNOR_SHADOW_ENABLED=false`, `MESSAGE_HUMAN_PRECEDENCE_ENABLED=false`, `MESSAGE_COOLDOWN_ENABLED=false`; validar config cache de FPM/workers. Global, tenants e instâncias devem ter OFF conhecido antes de futura elevação de teto. OFF não desativa integridade, claim, validação externa 422, nem o cooldown legado do AutoReplyService.
6. Conferir workflows n8n conforme guia atualizado: remover campos proibidos, manter Idempotency-Key, tratar 202/suppressed e impedir loops. Sem revisão de workflows ativos, compatibilidade externa não está comprovada. Decidir se o cliente exige menu no primeiro contato **novo**, percurso que o ciclo atual não configura. Não resolver essa diferença ativando políticas.
7. Registrar baseline de filas, erro HTTP, falhas de eventos, `sending`, incertezas e latência. Listar mensagens incertas e jobs atrasados, sem reenviá-los. Identificar operador, janela, release anterior e contatos de incidente.

## Publicação controlada: evitar versões concorrentes

Usar a separação existente `prepare-only` → troca do symlink → executor `activate`. O script padrão `deploy` troca o symlink antes de queue:restart, portanto **não garante ausência de workers antigos em execução**. Para esta primeira migração do pipeline, não usá-lo como deploy automático sem quiescência previamente comprovada.

O operador deve executar em janela autorizada:

1. Colocar a aplicação atual em manutenção (503, sem segredo de bypass divulgado), aguardar requests FPM em andamento e pausar o único acionador FeliTalk de `schedule:run`. Confirmar comportamento de redelivery dos webhooks durante a janela; não retornar sucesso para inbound que não foi persistido.
2. Parar **graciosamente somente** os programas Supervisor FeliTalk `felitalk-events`, `felitalk-automation`, `felitalk-background`, `felitalk-payments`, `felitalk-transcriptions` e, quando presentes, `felitalk-realtime`/`felitalk-reverb`. Conferir nomes reais e PID; aguardar saída de todos. Não usar kill para acelerar: uma tentativa em provider pode ter resultado incerto. Aguardar ou abortar a janela se não houver parada segura. Filas e cache não serão limpos.
3. Com nenhum produtor/worker antigo executando, criar/validar backup e confirmar flags OFF. Enviar o artefato do SHA revisado para `.deploy-incoming`, verificar checksum e chamar o **script existente** em modo `prepare-only`. Ele aplica migrations e caches no diretório novo, preservando `current`.

```bash
# Sintaxe futura; SHA/ARTEFATO precisam ser valores revisados, não placeholders literais.
bash deployment/deploy-release.sh SHA ARTEFATO prepare-only
```

4. Se prepare falhar, **não trocar current**. Inspecionar migration ledger e information_schema. MySQL DDL não é transacional como o ledger: se parte de uma migration aplicou antes de falhar, repetir cegamente pode causar duplicate column/index. Manter a manutenção, comparar cada coluna/índice com o código e preparar reparo aditivo revisado. Não inserir marcações manuais nem executar `migrate:rollback`. Se a migration anterior terminou, o ledger permite continuar a próxima; se houve efeito parcial dentro da mesma migration, exige diagnóstico específico.
5. Validar diretório `releases/SHA`, `release.json`, marker público, vendor, manifest, `.env` e storage apontando para shared. Guardar `readlink current` como PREVIOUS. Trocar o symlink **somente** pelo mecanismo atômico já usado em deploy-release.sh e chamar o executor administrativo restrito `felitalk-release-runtime activate SHA`. Não executar bootstrap-cutover. O executor verifica o caminho, recompila caches, sinaliza restart e recarrega apenas o FPM esperado.
6. Iniciar os programas FeliTalk sob o código novo e confirmar nenhum PID antigo; retomar o cron único. Enquanto a aplicação está em manutenção, workers sem `--force` aguardam. Retirar manutenção somente após verificar SHA e flags OFF e concluir a troca integral. Os workers passam a consumir, e os heartbeats devem renovar. Não permitir mistura de código como técnica de drenagem.
7. Executar os gates passivos abaixo. Readiness pode permanecer 503 até os heartbeats novos chegarem; não desligar checks para produzir verde. Prazo inicial de recuperação: cinco minutos ou o limite mais restritivo combinado com o operador. Falha exige manutenção novamente, parada segura e rollback do código.

Esse procedimento é operacional e precisa ser aplicado pelo executor autorizado da G0.4. Não se presume que o job de CI tenha sido adaptado ou que o ambiente Prod já exija aprovação humana.

## Verificações pós-deploy

Passivas (sem WhatsApp real): SHA em `/health/release`, marker e current; `/health/live`; `/health/ready` e CLI como `www`; migrations/índices; estado e PID dos workers; conexões/consumidores/lag das filas; cron e heartbeats; contagens de eventos falhos/bloqueados e incertezas; modos efetivos OFF por tenant/instância. Usar o PHP 8.3 documentado, não imprimir `.env`, cabeçalhos ou payload de failed_jobs.

```bash
/bin/bash deployment/php83-exec.sh artisan health:ready --json
/bin/bash deployment/php83-exec.sh artisan migrate:status
/bin/bash deployment/php83-exec.sh artisan messaging:status
/bin/bash deployment/php83-exec.sh artisan messaging:health
/bin/bash deployment/php83-exec.sh artisan messaging:uncertain --minutes=15
/bin/bash deployment/php83-exec.sh artisan queue:failed
```

`messaging:health` faz consultas e pode gravar log de alerta, mas não envia mensagens. `messaging:probe` **cria um evento**, portanto não é inspeção estritamente passiva. `messaging:dispatch`, retry, skip e reconcile são ações mutantes; não as usar como leitura.

SQL somente leitura, limitado ao contexto necessário:

```sql
SELECT `key`, JSON_EXTRACT(`value`, '$.mode') AS mode
FROM platform_settings WHERE `key` = 'message_governor.global';
SELECT id, JSON_EXTRACT(settings, '$.message_governor') AS governor
FROM organizations ORDER BY id;
SELECT id, organization_id, JSON_EXTRACT(settings, '$.message_governor') AS governor
FROM whatsapp_instances ORDER BY organization_id, id;
SELECT organization_id, whatsapp_instance_id, governor_status, governor_reason_code, COUNT(*) AS total
FROM conversation_messages WHERE created_at >= NOW() - INTERVAL 15 MINUTE
GROUP BY organization_id, whatsapp_instance_id, governor_status, governor_reason_code;
```

Checks ativos exigem autorização para mensagens reais e número de teste do operador: inbound autenticado → persistência → evento → worker → conversa; envio humano → provider → status; uma automação conhecida; pagamento/confirmacão, departamentos, agendamento e n8n conforme os recursos em uso. Correlacionar IDs sem corpo/segredo. Governança OFF não substitui esses smokes. Não enviar a clientes para “testar”.

## Ativação posterior por escopo

Primeiro comprovar estabilidade com código novo e políticas OFF. Qualquer regressão de código em OFF exige diagnóstico/rollback de código; alternar flags não desfaz mudanças no pipeline nem a validação 422 da integração.

1. Selecionar IDs reais do tenant piloto, instância e ator ativo com `is_platform_admin`; confirmar direito operacional do ator e registrar motivo. Confirmar todos os demais tenants OFF.
2. Preparar teto SHADOW: `MESSAGE_GOVERNOR_ENABLED=false`, `MESSAGE_GOVERNOR_SHADOW_ENABLED=true`, subflags de HP/cooldown true apenas como tetos. Atualizar cache/restart de forma controlada. Nenhum tenant fica ativo somente por essas flags.
3. Pelo `governor:mode`, configurar global/tenant/instância e as três políticas como SHADOW. Política tenant ausente é OFF; instância ausente herda tenant. Qualquer OFF ancestral vence. Conferir resolução efetiva de cada política, não apenas o JSON do tenant.

```text
php artisan governor:mode global shadow --actor=ATOR --reason="janela piloto aprovada"
php artisan governor:mode tenant shadow --organization=TENANT --actor=ATOR --reason="piloto"
php artisan governor:mode instance shadow --organization=TENANT --instance=INSTANCIA --actor=ATOR --reason="piloto"
php artisan governor:mode policy shadow --organization=TENANT --policy=duplicate_suppression --actor=ATOR --reason="observar menus"
# Repetir explicitamente para human_precedence e cooldown; conferir tetos globais/instância.
```

4. Medir decisões simuladas, menu legítimo/obsoleto, intervenção humana, pagamentos e latência. Revisar amostra de pelo menos 100 intenções e um período de pico do piloto; sem volume suficiente, ampliar observação. SHADOW pode ter observação limitada de auto-reply porque o cooldown legado pode impedir criar uma intenção. Ausência de supressões observadas não é prova de ausência de risco.
5. Para ENFORCE individual, elevar teto legado/global/contêineres do piloto a ENFORCE **mantendo as outras políticas em SHADOW**. Elevar somente `duplicate_suppression`, depois `human_precedence`, depois `cooldown`, com análise entre etapas. Não elevar a próxima por tempo decorrido. Configurações dos outros tenants continuam OFF. A policy de duplicação inclui menus contextuais; não há um quarto switch implícito.
6. Kill switch preferencial por instância/tenant/política persistida, observado na próxima resolução após commit. Emergência geral: `governor:mode global off --actor=ATOR --reason="incidente REFERENCIA"`. Não cancela provider já iniciado, não reverte supressões, não zera limite de falha e não autoriza reenviar incertas.

## Recuperação e rollback

Se apenas a decisão de uma política estiver errada, desligar o menor escopo e preservar a evidência. Falsa supressão confirmada de humano/pagamento/menu legítimo interrompe a política imediatamente; investigar cada intenção suprimida antes de eventual nova ação humana. Não converter todas para pending.

Se código falhar mesmo em OFF: manutenção, pausa de cron e parada graciosa dos programas FeliTalk; registrar in-flight/uncertain; trocar current para PREVIOUS validado com o mesmo mecanismo atômico; executar runtime activate para o SHA anterior; reiniciar apenas os programas FeliTalk, retomar cron, retirar manutenção e repetir health/SHA/filas. **Manter schema aditivo**. Não restaurar backup sobre banco com mensagens novas como rollback rotineiro e não executar down migrations. Não misturar versões de workers. Retorno ao código anterior perde as novas garantias; não deixar políticas “ativas” por inferência.

Falha de avaliação pré-provider: inspecionar evento/mensagem. G0.2-C permite `messaging:resolve ID retry` somente em falha comprovada antes do provider, mensagem pending/evaluation_failed, sem external ID/incerteza e abaixo do limite. Caso contrário, o comando recusa. `sending` ou delivery_uncertain: exigir evidência no provider e usar reconciliação individual; nunca retry cego, `queue:retry all` ou SQL para pending. Crash sem marcação pré-provider também exige reconciliação. Esse contrato atualizado prevalece sobre notas antigas que proibiam qualquer retry de message.send_requested.

## GO/NO-GO e incidentes

| Nível | Condição | Critério / ação |
| --- | --- | --- |
| P0 / NO-GO | Sem backup/restore utilizável, SHA divergente, migration parcial, espaço/lock sem plano, secrets no pacote, CI obrigatório falho | Não publicar; corrigir e repetir gates. |
| P0 / NO-GO | Workers antigos não podem ser quiescidos; job automático pode trocar código fora da janela | Não publicar até garantir exclusão de versões e controle de publicação. |
| P0 / incidente | Cross-tenant, mensagem real duplicada por regressão, envio sem autorização | Conter tráfego/envio, preservar incertezas e executar recuperação segura. |
| P1 / gate operacional | Workflows n8n ativos sem revisão; primeiro contato novo exige menu ausente; smoke real ainda não comprovado | Resolver o contrato/expectativa antes de habilitar o percurso; nenhuma mudança externa automática. |
| P1 conhecido | Ausência de staging; volume e locks reais desconhecidos; backup externo/retencão sem prova recente | Aceitação explícita no plano da G0.4 e janela OFF com observação; evidência local não remove esse risco. |
| P1 / desligar política | Uma falsa supressão confirmada de comunicação necessária | OFF imediato no escopo; investigação individual. |
| P1 / recuperar código | Readiness não recupera em cinco minutos; 5xx >1% por cinco minutos ou >2× baseline; fila cresce cinco minutos sem drenagem; falhas novas recorrentes em duas amostras | Manutenção, diagnóstico e rollback do código se atribuível à release. |
| P1 / investigar | Aumento de sending/uncertain, p95 dispatch >2× baseline ou >250 ms por dez minutos | Não reenviar; correlacionar provider/filas e avaliar conter a política. Limiares iniciais devem ser ajustados ao baseline pelo operador. |
| P2 | Melhorar cardinalidade/índices conforme telemetria, novos produtores, dashboard, APC | Fora desta publicação; não bloquear correção essencial com expansão de escopo. |

GO para uma futura publicação significa **todos os P0 fechados e gates operacionais conhecidos aceitos/verificados**, com artefato íntegro e rollback preparado. GO para ativar uma política é decisão posterior à estabilidade OFF e evidência SHADOW. A G0.3 não concede nenhum desses GO operacionais automaticamente.
