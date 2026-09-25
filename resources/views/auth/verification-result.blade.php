<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirmação de e-mail — FeliTalk</title>
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;padding:24px;">
    <main class="erpro-card" style="width:100%;max-width:480px;padding:34px;text-align:center;">
        @if($verified)
            <h1>E-mail confirmado</h1>
            <p>Sua conta foi confirmada. Entre com ela para continuar a configuração do FeliTalk.</p>
        @else
            <h1>Link inválido ou expirado</h1>
            <p>Entre na sua conta e solicite um novo link na tela de confirmação de e-mail.</p>
        @endif

        @auth
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">Sair e entrar na conta</button>
            </form>
        @else
            <a href="{{ route('login') }}" class="btn-primary-erpro" style="display:flex;justify-content:center;">Entrar</a>
        @endauth
    </main>
</body>
</html>
