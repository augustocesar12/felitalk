# Revisão e hardening de segurança

## Controles implementados

| Área | Controle |
|---|---|
| Login | limite de 5 falhas por combinação e-mail/IP por 10 minutos e teto de 20 falhas por IP |
| Rotas de autenticação | throttle adicional para login, cadastro e redefinição de senha |
| Enumeração de contas | usuário inativo, senha errada e empresa incorreta recebem mensagem genérica |
| Sessão | regeneração após login; invalidação e novo CSRF token no logout |
| Credenciais financeiras | armazenamento criptografado e remoção dos tokens do JSON comum |
| Webhook Asaas | segredo forte validado no cabeçalho e processamento idempotente |
| Cartão | checkout hospedado; PAN/CVV não trafegam nem são armazenados |
| CORS | origens explícitas por `CORS_ALLOWED_ORIGINS`; curingas não são padrão |
| Host header | somente `APP_URL`, localhost, `TRUSTED_HOSTS` e domínios verificados são aceitos |
| Cabeçalhos | `nosniff`, `SAMEORIGIN`, Referrer Policy, Permissions Policy, COOP/CORP e HSTS em produção HTTPS |
| APIs | rate limit global e por credencial de integração, com IP allowlist opcional |
| Multiempresa | login e sessão são confrontados com a organização resolvida pelo domínio |

## CORS

Defina apenas origens que realmente carregam APIs ou embeds no navegador:

```dotenv
CORS_ALLOWED_ORIGINS=https://erp.exemplo.com,https://portal.parceiro.com
```

CORS não protege chamadas servidor-servidor e não substitui autenticação. Webhooks não dependem de CORS. Evite `*` quando houver cookies ou dados privados.

## Produção

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://app.seudominio.com.br
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
TRUSTED_HOSTS=app.seudominio.com.br
```

No proxy, aceite somente HTTPS, preserve `Host`/`X-Forwarded-Proto` e restrinja acesso a `.env`, storage privado, artefatos de homologação e diretórios fora de `public`.

## Pontos que exigem operação contínua

- rotação periódica de tokens e segredos;
- MFA para Super Admin como próxima prioridade;
- logs centralizados e alerta para bloqueios de login/webhook;
- backup criptografado e teste de restauração;
- atualização de dependências e análise de vulnerabilidades;
- política de retenção para payloads financeiros e documentos fiscais;
- WAF/rate limiting no proxy para ataques volumétricos.
