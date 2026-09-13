# Central incorporável — API v1

Componente genérico para ERPs, CRMs, portais, sistemas contábeis e outros produtos. O sistema anfitrião mantém as regras de negócio; o ETEC-Pro mantém conversas, mensagens e permissões. Não compartilhe bancos.

## O que esta primeira versão entrega

- Sessão de uma hora, restrita a uma conversa e a uma identidade previamente vinculada.
- Link de entrada de uso único, válido por 60 segundos, armazenado apenas como hash.
- Autenticação independente: abrir o iframe não autentica o atendente no portal completo.
- Chat, histórico, anexos, respostas rápidas, reenvio de falhas e ações autorizadas de assumir/transferir/encerrar/reabrir.
- Contexto genérico (até 12 pares de rótulo e valor), escapado como texto, sem HTML ou execução de código.
- Eventos `etec-pro.ready` e `etec-pro.access-ended` com o anfitrião, usando origem exata.
- Revogação e permissões revalidadas a cada requisição. CSRF permanece ativo nas ações do iframe.

Ainda não implementados: provisionamento automático de usuários, sincronização de clientes, criação de conversas por API, webhooks de mensagens, renovação silenciosa e tela administrativa de integrações. O aplicativo chama esta API com um ID de conversa já existente no ETEC-Pro. Não há restrição comercial por plano nesta etapa; as capacidades são explícitas por aplicação.

## Implantação e cookies

Use HTTPS e, preferencialmente, subdomínios do mesmo domínio registrável: `erp.empresa.com` e `atendimento.empresa.com`. O cookie deve continuar exclusivo do host do ETEC-Pro; não amplie `SESSION_DOMAIN` para compartilhar sessões entre aplicações.

Em domínios diferentes, `SESSION_SAME_SITE=none` e `SESSION_SECURE_COOKIE=true` podem ser necessários, mas **não resolvem navegadores que bloqueiam cookies de terceiros**. A primeira versão não implementa Storage Access API. Para implantação universal, prefira domínio personalizado same-site. Não altere esses parâmetros no ambiente HTTP local. Nunca desative CSRF.

Configure `APP_URL` com a URL pública correta. O proxy deve preservar o CSP `frame-ancestors` específico da sessão nas rotas `/embed/*`, sem adicionar `X-Frame-Options: DENY/SAMEORIGIN` nessas respostas. Não remova a proteção do restante do portal. Evite registrar URLs `/embed/access/*` em analytics/access logs; elas contêm credenciais temporárias.

## 1. Cadastrar uma aplicação pelo terminal do servidor

```sh
php artisan migrate
php artisan integrations:create 1 "Meu ERP" https://erp.empresa.com --manage
```

O ID e o segredo são exibidos uma vez. Guarde o segredo em um cofre/variável de ambiente **somente no backend** do ERP. Sem `--manage`, a aplicação recebe apenas `read` e `reply`. Com a opção, também recebe `manage`. A aplicação pertence a uma única organização; crie credenciais distintas por organização. Não use curingas nas origens.

## 2. Vincular um atendente

```sh
php artisan integrations:link-user CLIENT_ID usuario-no-erp-27 145
```

145 é um usuário ativo já existente na mesma organização do ETEC-Pro. Configure suas filas e atribuições normalmente. O vínculo não aumenta permissões, não cria senha e não altera o perfil. Desativar o usuário ou remover sua visibilidade revoga o acesso efetivo. A API nunca aceita `role=admin` ou um usuário arbitrário.

## 3. Backend do sistema anfitrião emite a sessão

```http
POST /api/v1/embed/sessions
X-Client-Id: CLIENT_ID
Authorization: Bearer CLIENT_SECRET
Content-Type: application/json
Accept: application/json
```

```json
{
  "external_user_id": "usuario-no-erp-27",
  "conversation_id": 812,
  "parent_origin": "https://erp.empresa.com",
  "context": [
    {"label": "Cliente", "value": "ACME Ltda."},
    {"label": "Referência", "value": "Pedido 458"},
    {"label": "Próxima ação", "value": "Confirmar documentação"}
  ]
}
```

O backend deve obter `external_user_id` da própria sessão autenticada, verificar se esse atendente pode acessar o cliente/conversa e só então emitir a sessão. Nunca aceite esse identificador livremente do navegador. A origem deve corresponder exatamente à cadastrada, incluindo porta, sem barra final.

Resposta HTTP 201:

```json
{
  "url": "https://atendimento.empresa.com/embed/access/TOKEN_DE_USO_UNICO",
  "exchange_expires_in": 60,
  "session_expires_at": "2026-09-01T18:00:00+00:00",
  "conversation_id": 812
}
```

Não armazene o link em banco, logs ou localStorage. Não o pré-carregue: isso consumiria seu uso único. A página de entrada troca o token por autorização ligada à sessão do navegador e redireciona para uma URL sem token. Recarregar essa URL final funciona até expirar. Abrir outra conversa exige outra sessão. São preservadas até dez sessões incorporadas no mesmo navegador.

## 4. Frontend do sistema anfitrião

O endpoint `/integracoes/atendimento/sessao` abaixo deve existir no seu próprio backend e fazer a chamada anterior; não é uma rota do ETEC-Pro.

```html
<iframe id="atendimento" title="Atendimento ao cliente"
  style="width:100%;height:680px;border:1px solid #dce5e7;border-radius:12px"
  referrerpolicy="no-referrer"></iframe>
<script>
async function abrirAtendimento(conversationId) {
  const response = await fetch('/integracoes/atendimento/sessao', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    // Adicione aqui a proteção CSRF exigida pelo seu framework.
    body: JSON.stringify({conversation_id: conversationId})
  });
  if (!response.ok) throw new Error('Não foi possível abrir o atendimento');
  const session = await response.json();
  document.getElementById('atendimento').src = session.url;
}
window.addEventListener('message', event => {
  const frame = document.getElementById('atendimento');
  if (event.origin !== 'https://atendimento.empresa.com' || event.source !== frame.contentWindow) return;
  if (event.data?.type === 'etec-pro.ready') console.log('Atendimento disponível');
});
</script>
```

Abaixo de 760px, o contexto fica em um painel acionado pelo botão no cabeçalho, mantendo espaço para digitar. Não envie dados confidenciais desnecessários no contexto: ele é persistido na concessão de sessão.

## Revogação e erros

```sh
php artisan integrations:revoke CLIENT_ID
```

- 401: credencial inválida, sessão sem vínculo com navegador ou expirada.
- 403: organização/usuário/aplicação desativada, acesso ou capacidade negada.
- 404: conversa ou identidade não encontrada no escopo da aplicação.
- 410: link expirado ou já consumido.
- 422: campos/origem inválidos.
- 429: limite de requisições.

Na expiração, o anfitrião deve emitir uma nova sessão. Transfers para filas sem acesso podem retornar 403; isso é intencional. Comandos financeiros/escolares (`/cobrar`, `/vendermesas`, etc.) ficam bloqueados neste componente genérico.

Antes de produção: validar HTTPS/cookies com o domínio real, configurar retenção dos contextos e auditoria, política de CSP/proxy, testes do provedor WhatsApp e rotinas de rotação de credenciais. A migração cria novas tabelas, sem modificar conversas existentes.
