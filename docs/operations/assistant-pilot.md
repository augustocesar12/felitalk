# Assistente FeliTalk – piloto de produção de pizzas

## Limites e responsabilidade

Sem tickets, agendamento, banco ou financeiro oficial. A licença ERPRO deve trazer explicitamente assistant.enabled=true e limites assistant_groups, assistant_users e assistant_daily_messages. Sem concessão local. FeliTalk autentica o webhook, guarda os registros e calcula valores inteiros em centavos; a IA interpreta apenas candidatos. n8n não é necessário nas Sprints 0–2 e não recebe acesso ao banco. Integração futura somente via API autenticada e escopada.

## Homologação antes de ativar

- Inspecionar CI das branches e executar regressões de atendimento/agendamento; validar concorrência em MySQL, Redis e filas com eventos repetidos em paralelo.
- Conferir versões reais do Evolution Go e o payload MESSAGE com Info.ID, Info.Chat (grupo), Info.Sender, Info.IsGroup, Info.IsFromMe, instanceId, instanceToken e Message.extendedTextMessage.contextInfo.mentionedJID. Se a forma divergir, manter desligado. Não registrar payload integral nem tokens; usar fixture anonimizada. Validar menção real, texto @ sem menção, JID tipo LID, mensagem do próprio bot e texto silencioso.
- Usar outra instância física Evolution; nunca alterar webhook, número, configurações ou fila do atendimento. A instância central deve estar conectada e receber eventos MESSAGE de grupos. Verificar envio a JID de grupo pela API sem normalizar para telefone. Checar que não há filtro de grupos global que afete o atendimento.
- Validar licenciamento ERPRO e sincronização assinada. Não conceder a licença em qualquer outra empresa.
- Em ambiente de homologação, aplicar migrações e importar a instância previamente criada/conectada com php artisan assistant:central --remote-id=ID. O token é solicitado sem eco. Configurar URL apresentada exclusivamente no Evolution central. Conferir se o domínio canônico coincide com ASSISTANT_WEBHOOK_BASE_URL. Não usar o token de outro canal.
- Configurar worker separado, exemplo deployment/supervisor/felitalk-assistant.conf.example, com Redis e retry_after maior que timeout. Nunca reprocessar estado processing/delivery_uncertain automaticamente; revisão de operador.
- Habilitar ASSISTANT_ENABLED=true e ASSISTANT_ALLOWED_ORGANIZATIONS=ID somente para organização de teste. Manter ASSISTANT_PROCESSING_ENABLED=false, ASSISTANT_DEDICATED_ENABLED=false e ASSISTANT_AUTO_POST_ENABLED=false.
- No painel Assistente / Configurar, selecionar número central, cadastrar JID de grupo real e usuário(s), distinguir participante de revisor e ativar configuração do tenant. Limites do piloto: 1 grupo, 20 usuários, 200 mensagens/dia (contrato pode reduzir). Testar somente os autorizados.
- Em homologação, habilitar ASSISTANT_PROCESSING_ENABLED=true e recarregar configuração/workers. Toda interpretação fica pendente por padrão, mesmo de alta confiança. Operador revisa no painel e lança explicitamente. Após corpus representativo e comparação com lançamentos manuais, avaliar ASSISTANT_AUTO_POST_ENABLED=true. Não tratar confiança numérica da IA como garantia. Anexos sempre pendentes.
- Anexos: instalar e validar scanner ClamAV (ASSISTANT_SCAN_BINARY), acesso ao armazenamento privado, quota, credencial AI, OCR PDF/imagem e transcrição, testar PDF, imagem, áudio, arquivo inválido, tamanho >5MB e repetição. Somente então habilitar ASSISTANT_MEDIA_ENABLED=true. Não divulgar anexos, saldos individuais nem conteúdo privado em grupo.
- Comandos agrupados: resumo, como estamos, conferir #ID, fornecedor pago #ID, reembolsar #ID (revisor). No privado, usuário com mais de um vínculo deve selecionar empresa ID; a seleção expira. No grupo, só há resposta quando o metadado contém menção real. Os registros são isolados por organização e workspace.
- Desativação: ASSISTANT_PROCESSING_ENABLED=false + recarregar config/workers; desativar na empresa; revogar vínculos. Não reverter migrações com dados reais nem excluir histórico. Nenhuma mudança necessária em atendimento/agendamento.
- A conexão exclusiva está atrás de ASSISTANT_DEDICATED_ENABLED; requer homologação adicional do QR, callbacks e conflito de número físico. Não habilitar no piloto.
