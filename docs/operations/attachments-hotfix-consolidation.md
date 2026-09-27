# Consolidação dos hotfixes de anexos — 27/09/2026

## Escopo e evidência

Comparação do handoff `docs/melhoria_anexos.txt` com o código local, MASTER_PLAN, baseline operacional e restore de 24/09/2026. Não houve navegador, acesso à produção, cópia de arquivos de `current`, deploy, envio WhatsApp ou chamada real à OpenAI. O relato do aaPanel é a referência dos hotfixes; diferenças adicionais não descritas no handoff não foram verificadas no host.

As alterações locais de Evolution Go, extração de mídia, readiness e testes existentes antes desta tarefa foram preservadas e integradas. O onboarding, licenciamento e as verificações de `MessagingAccessPolicy` permanecem nos serviços existentes.

## O que já existia e foi reaproveitado

- `ConversationAttachment`, transcrição, OCR, armazenamento privado e controllers autenticados.
- Captura de anexos no processamento de mensagens e pipeline de eventos persistidos.
- Portal geral de anexos, políticas de departamentos, preview/download nas mensagens e histórico paginado.
- Transcrição manual com `AUTOMATIC=false`, normalização MIME/filename na OpenAI e worker `transcriptions` como `www`.
- Releases por SHA, `.env` e storage compartilhados, gates HTTP de readiness/revisão e rollback do symlink.

## Comparação com Atendimento Escolar

Consultadas as cópias locais em `C:/laragon/www/atendimento` e `C:/laragon/www/etec`: `resources/views/conversations/attachments/index.blade.php`, sidebar e formulário de conversa. O portal escolar oferece filtros de tipo, departamento, remetente, cliente e período; tabela com nome/MIME/tamanho, remetente, direção/data e ações abrir/baixar/conversa. A cópia `etec` também contém consulta de contexto com anexos e indicadores OCR. Não foi encontrada nessas telas consultadas uma galeria modal por conversa pronta para copiar.

O FeliTalk já tinha o mesmo domínio e portal. Foram adaptadas as ações e informações para uma galeria da conversa, mantendo os botões/Bootstrap e controles de acesso do FeliTalk. O modal tem filtros de tipo e direção, páginas de 12 anexos, imagens, PDF, players de áudio/vídeo, remetente/data/MIME/tamanho/ID da mensagem, link para a mensagem original e textos completos de transcrição/OCR conforme entitlement. No mobile usa modal fullscreen. A UI consulta apenas `ConversationAttachment`.

## Alterações consolidadas

| Item do handoff | Implementação local |
| --- | --- |
| Entitlement ERPRO | `audio_transcription` mapeado para `audio-transcription`; chave local e negações explícitas preservadas. |
| Data URI | Parsing com parâmetros MIME, Base64 estrito e whitespace; entradas inválidas não viram requests HTTP. |
| Captura inbound | Job `CaptureInboundConversationAttachment` na fila existente `default`, pós-commit, tenant e licença verificados, tentativas limitadas e lock por tenant/mensagem. Meta e Evolution usam o mesmo serviço. |
| Idempotência/storage | Registro existente reutilizado; nomes e pastas determinísticos em retries; tamanho calculado pelo binário real e falha de escrita detectada. Data URI não é duplicada em metadata do anexo. |
| Extensão OGG | MIME normalizado escolhe a extensão de arquivos novos, mesmo se o nome recebido tiver extensão incorreta. Nenhum arquivo antigo é renomeado automaticamente. |
| Evolution Go nativo | Multipart `number/type/caption/filename/file` em `/send/media`; Evolution API legado mantém JSON/Base64. ID de `data.Info.ID` também é reconhecido. |
| Rejeições | Log contém status, organização, instância, anexo, tipo e duração; não imprime corpo que possa repetir chave/Base64. |
| Upload | Limites em `config/attachments.php`/`.env.example`, usados pelo controller, serviço e resumo da interface. Defaults preservados: 10/20/20/30 MB; não há aumento indiscriminado para 100 MB. |
| Reprodução | Downloads locais privados usam `BinaryFileResponse`, com suporte a HTTP Range para áudio/vídeo. |
| Transcrição | Texto completo mantido no banco e Blade, com regressão para texto longo/escaping; log diário usa permissão `0660`. Não há evidência local de truncamento no Blade. |
| Deploy | Executor fixo como root para preparar permissões, executar Artisan como `www`, limpar/recriar caches, reiniciar filas e recarregar PHP-FPM. Cache de negócio/locks é preservado com `optimize:clear --except=cache`. |

Arquivos principais: `config/event_engine.php`, `config/attachments.php`, `.env.example`, `config/logging.php`, `app/Services/WhatsApp/ConversationAttachmentService.php`, `EvolutionGoService.php`, `app/Jobs/CaptureInboundConversationAttachment.php`, `app/Services/Messaging/IncomingMessageProcessor.php`, controllers de webhook/conversa/anexos, views da galeria, `routes/web.php`, scripts em `deployment/` e `.github/workflows/main.yml`. O readiness local pré-existente que sonda `whatsapp-attachments` foi preservado.

**Migrations:** nenhuma. **Supervisor:** nenhum novo worker necessário; `default` já existe. `transcriptions` mantém o template existente. **Endpoint novo:** `GET /conversations/{conversation}/attachments` (`conversations.attachments.gallery`). Endpoints existentes de download e transcrição foram reaproveitados; `GET /conversations/{conversation}?message_id=...` permite localizar histórico visível antigo. Sem mudanças em endpoints externos de licenciamento ou contratos Meta.

## Pré-requisito administrativo para o próximo deploy

O usuário `deploy_felitalk` não é root e não lê o storage privado. A configuração SSH/GitHub informada pelo operador habilita autenticação, mas não concede permissão para recarregar FPM/corrigir arquivos de root. Antes de publicar, instalar **uma vez** o executor restrito abaixo. Ele fica fora da árvore gravável pelo deploy; não executar novamente o bootstrap do layout.

Transferir os três arquivos revisados `deployment/felitalk-release-runtime.sh`, `deployment/runtime-permissions.py` e `deployment/felitalk-release-runtime.sudoers.example` para `/home/deploy_felitalk/.deploy-bin/`. Essa transferência é provisionamento do executor, não publicação de código em `current`. Conferir o conteúdo/checksums contra o commit revisado antes de instalar como root.

No terminal administrativo do servidor:

```bash
install -d -o root -g root -m 0755 /usr/local/libexec/felitalk
install -o root -g root -m 0755 /home/deploy_felitalk/.deploy-bin/felitalk-release-runtime.sh /usr/local/sbin/felitalk-release-runtime
install -o root -g root -m 0644 /home/deploy_felitalk/.deploy-bin/runtime-permissions.py /usr/local/libexec/felitalk/runtime-permissions.py
visudo -cf /home/deploy_felitalk/.deploy-bin/felitalk-release-runtime.sudoers.example
install -o root -g root -m 0440 /home/deploy_felitalk/.deploy-bin/felitalk-release-runtime.sudoers.example /etc/sudoers.d/felitalk-release-runtime
visudo -c
runuser -u deploy_felitalk -- sudo -n /usr/local/sbin/felitalk-release-runtime preflight
```

O executor valida SHA, paths, symlinks de `.env`/storage e o master PHP-FPM 8.3. A correção de ownership utiliza descritores de arquivos/diretórios, recusa symlinks, hardlinks e mounts inesperados e não concede acesso ao storage privado ao deploy. `www` passa a criar logs/caches/mídias; Composer permanece como deploy. O helper PHP-FPM faz reload gracioso do master configurado; se ele for compartilhado por outros sites PHP 8.3, o reload também recicla esses processos. Validar essa condição no provisionamento.

**Sem executor/sudo pronto, o script aborta no preflight antes de migrations e troca de `current`.** Em 27/09/2026 o operador informou que o executor restrito foi provisionado, o preflight passou e o primeiro deploy real via GitHub Actions terminou com sucesso. Esse registro não foi reverificado durante a implementação local do envio múltiplo. `prepare-only` também exige o executor e aplica migrations; não é um dry-run de banco.

## Publicação e rollback

Somente GitHub Actions: revisar/integrar o commit na `main`; o workflow testa, gera o artefato do SHA, transfere por SSH e chama `deploy-release.sh`. O operador informou que cadastrou os três secrets SSH em `Prod` e que o login local identificou `deploy_felitalk`; nenhuma leitura dos secrets ou execução do workflow foi feita aqui.

O script instala dependências, prepara a release, executa migrations compatíveis como `www`, troca `current`, reinicia filas/recarrega FPM e exige readiness e SHA correto por HTTP/arquivo estático. Se falhar após a troca, retorna ao symlink anterior e executa a ativação daquela release. Migrations não são revertidas. A release antiga não é sobrescrita/removida, incluindo seus hotfixes locais para auditoria. Não copiar arquivos manualmente para `current`, não usar FTP, não reenviar `delivery_uncertain` e não executar `queue:retry all`.

## Validação

- Suíte PHP completa em PHP 8.3/SQLite: 589 testes, 3.169 assertions, zero falhas na primeira rodada completa com estas correções.
- Rodada final direcionada após revisão de ID nativo/política do job e texto longo: 154 testes, 926 assertions, zero falhas.
- JavaScript: 8 testes aprovados; build Vite aprovado; Pint e `git diff --check` sem erros ao finalizar.
- `bash -n` dos scripts aprovado; sintaxe dos dois arquivos Python validada.
- Quatro testes Linux de permissões/recusa de links adicionados ao job de CI. Não foram executados localmente: esta estação não tem Linux/WSL nem Docker disponível. O CI deve passar antes de qualquer publicação.
- Cobertura nova: JPEG/PNG/PDF/OGG/MP3/M4A/MP4 em Data URI; extensão/MIME/tamanho real; entrada inválida; duplicatas; isolamento de tenant; retry de download; upload configurável; galeria/filtros/paginação/departamentos; texto longo/XSS; Range e localização de mensagem antiga. Os testes multipart dos quatro tipos e download nativo PDF locais pré-existentes foram preservados. Suites atuais Meta/legado/transcrição continuam passando.

## Riscos e pendências

- Não foi comparado o conteúdo físico da release ativa com o commit; a consolidação cobre o handoff e os diffs locais disponíveis.
- Manter a verificação do executor, workers, permissões e PHP-FPM como gate de cada release; o provisionamento, preflight e primeiro deploy via GitHub Actions foram informados como concluídos pelo operador em 27/09/2026.
- Áudios antigos com `.mp3` no nome não foram renomeados; arquivos novos respeitam o MIME e o download local suporta Range.
- O relato de transcrição cortada precisa de comparação com o registro real em produção; localmente banco/view mantêm texto completo.
- A instância antiga com webhook 401 exige auditoria das configurações reais e permanece uma tarefa operacional separada. Nenhuma instância foi apagada/desabilitada.
- Homologação real de vídeo/áudio outbound e Meta requer tenant/número de teste. Testes locais com mocks não comprovam entrega real.
- Backups externos/retensão permanecem pendentes conforme restore/baseline; este trabalho não redefine RPO/RTO.

Próxima etapa: manter os quatro testes Linux no CI e homologar mídias com destinatário de teste autorizado em cada provider.
