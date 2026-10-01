# Embedded Signup: retorno do popup e COOP

O middleware `SecurityHeaders` permite `Cross-Origin-Opener-Policy: same-origin-allow-popups`
somente em GET nas rotas `onboarding.show` e `settings.whatsapp-instances.index`,
que carregam o Embedded Signup. As demais rotas continuam com `same-origin`.
Os demais headers de segurança são preservados.

`same-origin` pode separar a página e o popup OAuth em grupos de navegação
distintos, impedindo a entrega do código e dos eventos `WA_EMBEDDED_SIGNUP`.
A exceção preserva essa comunicação sem ampliar CORS ou remover a validação
da origem das mensagens do Facebook.

Após publicar pelo fluxo normal de releases, recarregar a página de canais
antes de iniciar outro login. Conferir o header da resposta HTML autenticada;
um redirecionamento de visitante para `/login` não comprova o header da página.
Validar na auditoria `whatsapp.meta.signup_diagnostic` o callback com `has_code`
e o evento final com os identificadores necessários, e depois a conexão do canal.
Não registrar códigos OAuth ou tokens. O teste real depende da conclusão do
consentimento pelo administrador na Meta.

Referência: https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Cross-Origin-Opener-Policy
