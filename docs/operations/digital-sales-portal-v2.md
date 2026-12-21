# Portal digital V2 — P0 / NO-GO

## Escopo da sprint
- Entrega única e idempotente após pagamento ou cortesia em web, aplicativo e assistente; WhatsApp da empresa, e-mail opcional, status real de envio, cópia e reenvio do link permanente; sem dependência do n8n na venda manual.
- Autenticação OTP WhatsApp, sessão segura por empresa e comprador; compatibilidade com acessos anteriores. Cadastro e confirmação do telefone para pedidos/cortesias sem telefone; manter login legado por e-mail até vinculação verificada. Não vincular compras por nome/apelido ou telefone não verificado. Limites de tentativas, hash dos códigos, expiração curta, uso único, sessão regenerada, resposta que não enumera compradores e nenhum OTP em logs.
- Login responsivo com marca FeliTalk e personalização da empresa; biblioteca com árvore produtos/combos, pesquisa, histórico e suporte.
- PDF.js local e versionado, sem CDN público nem URL do bucket; leitura por rota autenticada, zoom, busca, miniaturas, páginas, fullscreen e download da mesma cópia marcada.
- Manter marca incorporada em todas as páginas: diagonal, laterais, nome, data e referência. Preservar R2 original privado.
- Ajustar concorrência, cache, observabilidade e Range. Avaliar job de pré-geração idempotente após concessão/pagamento, respeitando limites/privacidade/revogação e sem condicionar a liberação ao processamento; metrificar antes de ativar.
- Atualizar contratos mobile e Flutter, incluindo detalhes, reenvio/cópia e telefone de cortesia, sem alterar atendimento/agendamento.

## Primeiro incremento: entrega de PDF
O lock global antes abrangia a execução inteira do Python. Agora há locks por faixa de hash, dois slots simultâneos por padrão (configurar DIGITAL_SALES_WATERMARK_PARALLELISM entre 2 e 4 após homologação) e lock de metadados curto. O mesmo PDF é reutilizado; a expiração e capacidade existentes continuam válidas. O original permanece privado. A rota autenticada passa a responder a Range simples com 206 e intervalos inválidos com 416. A saturação extrema ainda pode retornar 503 com Retry-After; não significa que o servidor de produção já esteja homologado.

## Diagnóstico de produção (sem imprimir credenciais ou material)
A partir do diretório current, como usuário web, verificar configuração e permissões:
```sh
sudo -u www bash deployment/php83-exec.sh artisan tinker --execute='dump(["python" => config("digital_sales.watermark_python"), "cache_parent_writable" => is_writable(storage_path("app/private")), "cache_directory_writable" => is_dir(storage_path("app/private/digital-watermarks")) ? is_writable(storage_path("app/private/digital-watermarks")) : null, "parallelism" => config("digital_sales.watermark_parallelism")]);'
```
Executar o Python indicado pela configuração como www:
```sh
sudo -u www python3 -c 'import pypdf, reportlab; print("dependencias OK")'
```
Se a configuração usar outro executável, usar esse caminho. Verificar leitura R2 de um produto de teste da empresa autorizada via readStream, fechando o recurso sem imprimir conteúdo. Verificar espaço em disco, logs de aplicação (evento Digital PDF personalization unavailable, campos stage e python_exit_code), timeout de PHP-FPM/Nginx e execução dos workers. Não alterar permissões para 777. Testar duas sessões autorizadas independentes gerando PDFs distintos ainda não em cache, repetir e validar 200/206, marcas em todas as páginas, ausência de leitura cruzada e revogação.

## Critérios de fechamento
- [ ] Venda via app, web e assistente; cortesia, pagamento e reenvio WhatsApp; entrega rastreável; e-mail opcional.
- [ ] Link permanente e OTP WhatsApp; migração compatível, sessão persistente e isolamento.
- [ ] Biblioteca responsiva com produtos/combos, busca, histórico, suporte e visualizador PDF.js.
- [ ] Arquivos marcados em leitura/download e original privado.
- [ ] Testes concorrentes, Range, cache, permissões, R2, Python e regressões de atendimento/agendamento.
- [ ] CI e homologação real de ponta a ponta antes de declarar GO.
