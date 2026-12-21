<!doctype html>
<html lang="pt-BR">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Meus materiais</title></head>
<body style="font-family:system-ui,sans-serif;color:#132539;padding:2rem">
<main>
    <h1>Acessar meus materiais</h1>
    <p>Informe o e-mail usado na compra ou cortesia.</p>
    @if(! empty($loginError)) <p role="alert">{{ $loginError }}</p> @endif
    <form method="POST" action="{{ route('digital-portal.direct.consume') }}">
        @csrf
        <input id="access-token" type="hidden" name="token" value="{{ $token ?? '' }}">
        <label for="email">E-mail</label>
        <input id="email" type="email" name="email" autocomplete="email" required maxlength="255">
        <button type="submit">Entrar</button>
    </form>
    <noscript>Ative JavaScript para abrir seu link de acesso.</noscript>
</main>
<script>
(() => {
    const token = window.location.hash.slice(1);
    if (/^[A-Za-z0-9]{64}$/.test(token)) {
        document.getElementById('access-token').value = token;
        window.history.replaceState(null, '', window.location.pathname);
    }
})();
</script>
</body>
</html>
