# Conectar Codex ao n8n

Ha duas conexoes independentes: FeliTalk-n8n em execucao usa webhooks/API documentados em event-engine.md; Codex-n8n permite construir e revisar workflows.

A documentacao atual do n8n informa criacao/edicao via MCP nativo a partir da versao 2.13.0. Portanto nao e necessario criar um servidor MCP proprio em versoes compativeis. Conferir a versao instalada antes; a tela mais recente de configuracao aparece a partir de 2.33.0.

1. No n8n de desenvolvimento, abrir Settings > Instance-level MCP e Enable MCP access.
2. Usar Connect > OAuth e selecionar Codex quando essa tela existir. Copiar a Server URL exibida.
3. No terminal local com Codex CLI instalado:

```powershell
codex mcp add n8n --url "https://SEU-N8N/mcp-server/http"
codex mcp login n8n
```

Concluir a autorizacao no navegador com sua conta n8n. O login OAuth pertence ao usuario e dispensa colocar chaves nesta conversa. Reabrir a tarefa/app se o servidor nao aparecer na lista de ferramentas.

Alternativa: adicionar ao config.toml do Codex, usando o arquivo de exemplo codex-n8n.example.toml. O token MCP e diferente da API key REST; usar N8N_MCP_TOKEN no ambiente local do Codex, nao o .env Laravel. OAuth e o caminho preferido.

Permitir no n8n acesso apenas aos workflows/projeto necessarios e habilitar Available in MCP conforme a versao. A busca pode exibir previews de workflows acessiveis ao usuario. Usar uma conta com acesso ao ambiente de desenvolvimento; nao presumir isolamento por cliente MCP. Pedir ao Codex para criar um fluxo em rascunho e executar primeiro com dados ficticios. A conexao nao instala uma IA permanente dentro dos workflows.

Depois de conectado, um pedido pratico: "Liste as ferramentas do n8n, crie um workflow de desenvolvimento para receber eventos FeliTalk e criar oportunidade usando Idempotency-Key. Configure a validacao da assinatura antes de qualquer acao e use credenciais vinculadas a uma empresa. Teste sem enviar mensagens reais."

Sem URL/versao e autenticacao do seu n8n, a conexao externa nao foi efetuada. O codigo do FeliTalk nao depende de o Codex estar conectado para processar eventos.

Fontes verificadas:
- https://docs.n8n.io/connect/connect-to-n8n-mcp-server
- https://docs.n8n.io/connect/connect-to-n8n-mcp-server/mcp-client-examples
- https://learn.chatgpt.com/docs/extend/mcp?surface=cli
