# Compartilhamento externo seguro de anexos — evolução #84

Status: proposta técnica, sem autorização de uso em produção.

## Objetivo

Oferecer duas modalidades explícitas de entrega de um arquivo: anexo nativo (quando o canal suporta o formato e tamanho) e compartilhamento externo protegido. A modalidade automática sugere o compartilhamento quando o formato não é aceito como mídia pelo provedor; o atendente confirma antes do envio. O link também pode ser escolhido para formatos que o canal aceita. Respeitar as políticas de conteúdo, consentimento, janela de atendimento e templates do provedor; não mascarar MIME, extensão ou conteúdo e não usar compartilhamento para contornar restrições de conteúdo.

## Responsabilidades

- FeliTalk: validação, autorização por tenant/conversa, configuração operacional, armazenamento, compartilhamento, auditoria e revogação.
- ERPRO: quota e limites comerciais, quando disponíveis no contrato de licenciamento; não inventar novos grants nem presumir sua existência.
- Adaptador do canal: compatibilidade nativa, janela de atendimento, template autorizado e status da mensagem de link.
- Cloudflare R2: armazenamento privado e transferência por URL S3 pré-assinada de curta duração.

## Entregas e dependências

### P3 — Política de anexos independente do canal

Separar validação de segurança e compatibilidade de transporte. Preservar as políticas fiscais existentes, limites de arquivo/lote, reserva de quota, isolamento e downloads autenticados. Formatos desconhecidos são documentos opacos, sem preview, OCR ou execução automáticos. Validar extensão/MIME real e nome, bloquear executáveis, chaves privadas e formatos restritos. A ampliação de formatos permanece desabilitada até aprovação da política e inspeção de segurança. Expor decisão nativo/link/recusado com motivo; não enviar por link automaticamente se o upload falhou por segurança. Testar Meta e Evolution Go com adaptadores fake e fixtures sintéticas.

### P4 — Núcleo de compartilhamento

Entidade de compartilhamento independente do anexo, vinculada à organização, conversa, destinatário autorizado e criador. Token opaco aleatório de alta entropia; armazenar digest, não token em claro. Vencimento, revogação, autorização de criação/renovação e auditoria. Validade inicial proposta de 24 horas, sujeita à política do tenant. Renovar mediante nova concessão e invalidar anterior. Exclusão do anexo ou encerramento do acesso externo invalida novas concessões. Não duplicar arquivo/quota. Idempotência em criação e envio; distinguir status de mensagem, compartilhamento e solicitação de download. Não registrar URL/token integral em logs, telemetria ou analytics.

### P5 — Página externa e R2

Bucket privado; página HTTPS em domínio controlado pelo produto. GET da página não conta como download nem emite URL R2; ação explícita de download via POST com proteção contra abuso. Verificar token, validade, revogação, classificação, autenticação adicional quando exigida, estado de inspeção e existência do arquivo a cada emissão. Gerar URL R2 de 1–3 minutos somente após autorização, com Content-Disposition attachment, nome seguro e MIME apropriado; sem cache público, sem indexação, sem referências externas ou scripts de terceiros. Link é credencial de acesso: se encaminhado, pode ser usado por terceiro enquanto válido. Para documentos pessoais/fiscais classificados como sensíveis exigir verificação adicional do destinatário antes da emissão; se indisponível, não compartilhar. Revogação impede novas emissões, mas URL R2 já emitida pode permanecer válida até expirar; não prometer revogação instantânea de downloads em curso. Registrar solicitações autorizadas, não afirmar que download foi concluído sem evidência. Revisar logs do proxy, CDN e provedor. R2 indisponível: falha fechada, sem fallback público.

### P6 — Integração ao atendimento

Seletor Automático (nativo quando possível; confirmação do link caso contrário), Anexo nativo, Link protegido. Mostrar nome, tamanho, modalidade e validade antes do envio. Mensagem de texto ou template de URL aprovado conforme política do provedor; nenhuma tentativa de disfarçar documento. Manter anexo e status na conversa. Não criar concessão ativa sem inspeção aprovada. Em falha de dispatch permitir retry idempotente e revogar concessões órfãs. Aplicar permissões existentes e isolamento em todos os caminhos web/mobile e automação.

### P7 — Administração

Opt-in por organização inicialmente desabilitado. Permitir validade, limite de arquivo, habilitação do fallback e exigência de verificação adicional dentro de tetos seguros. Limite efetivo = mínimo de licença (se contratualmente definido), política local e infraestrutura; aplicar limites nativos do provedor somente na modalidade nativa. Configuração não pode desligar segurança obrigatória. Gestão na conversa: estado, validade, solicitações auditadas, revogar e renovar com autorização. Nunca mostrar tokens de outros tenants.

### P8 — Inspeção, integração e homologação

Implementar quarentena e scanner antes de habilitar formatos genéricos ou compartilhamento externo em produção, ainda que P3–P7 sejam desenvolvidos primeiro. Falha/timeout/resultado inconclusivo não libera link. Inspecionar arquivos compactados com limites de expansão/tempo e rejeitar arquivos não inspecionáveis. Cobrir proteção contra arquivos ativos, nomes maliciosos, MIME forjado, acesso cruzado, tokens inválidos/expirados/revogados, concorrência, prévias automáticas, quotas, retries, exclusão, revogação e verificação adicional. Usar apenas dados sintéticos; confirmar hashes e nomes. Testar limites reais do PHP/proxy/storage e provedores, web e mobile. Revisar política de privacidade, retenção e termos dos canais antes de ativar. Deploy separado com flag desabilitada; ativação piloto somente após aceite.

## Critérios de aceite

1. PDF compatível envia nativamente por padrão; opção de link disponível quando autorizado.
2. XML/CSV/ZIP/RAR válidos e inspecionados podem ser oferecidos por link se a política e o canal permitirem; RAR não inspecionável continua recusado.
3. Arquivo inseguro, acima do limite ou sem quota é recusado em ambas as modalidades.
4. Nenhum bucket público, token permanente, acesso entre empresas ou chave privada compartilhada.
5. Expiração e revogação impedem novas concessões; arquivos permanecem sob retenção normal.
6. Sem emissão de URL por preview; download sempre forçado, sem renderização de conteúdo ativo.
7. Auditoria distingue clique/solicitação de download de transferência efetivamente concluída.
8. Nenhuma mudança nas integrações atuais de envio nativo até regressão e piloto aprovados.

Referências internas: fiscal-documents-issue-84.md, config/attachments.php, AttachmentStorageService, ConversationAttachmentService e ConversationAttachmentController.
