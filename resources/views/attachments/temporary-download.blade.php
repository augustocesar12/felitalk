<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>FeliTalk | Download</title>
</head>
<body>
    <main>
        <h1>FeliTalk — Download de documento</h1>
        @if($unavailable ?? false)
            <p>Link indisponivel, invalido ou expirado. Solicite um novo envio ao atendente.</p>
        @else
            <p>Para receber o documento, confirme o download. Nao compartilhe este link com terceiros.</p>
            <form method="POST" action="{{ route('attachments.temporary.download', [], false) }}">
                @csrf
                <input type="hidden" name="token" id="downloadToken">
                <button type="submit" id="downloadButton" disabled>Baixar arquivo</button>
            </form>
            <p id="linkHint" role="status"></p>
            <noscript>Habilite JavaScript para utilizar este link.</noscript>
            <script>
                const token = window.location.hash.slice(1);
                if (/^[a-f0-9]{48}$/.test(token)) {
                    document.getElementById('downloadToken').value = token;
                    document.getElementById('downloadButton').disabled = false;
                } else {
                    document.getElementById('linkHint').textContent = 'Link incompleto. Solicite um novo envio.';
                }
            </script>
        @endif
    </main>
</body>
</html>
