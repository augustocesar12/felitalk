<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirme seu e-mail</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;padding:24px;">
    <main class="erpro-card" style="width:100%;max-width:480px;padding:34px;text-align:center;">
        <div style="width:58px;height:58px;border-radius:18px;background:#dff6f0;color:#087f6d;display:grid;place-items:center;font-size:25px;margin:0 auto 18px;">
            <i class="bi bi-envelope-check"></i>
        </div>
        <h1 style="font-size:24px;font-weight:800;margin-bottom:8px;">Confirme seu e-mail</h1>
        <p style="font-size:14px;color:#6b7280;line-height:1.6;margin-bottom:20px;">
            Enviamos um link para <strong style="color:#111827;">{{ auth()->user()->email }}</strong>. Abra-o para ativar sua empresa e conectar o WhatsApp.
        </p>

        @if(session('status') === 'verification-link-sent')
            <div class="alert-erpro" style="background:#e8f7f2;color:#087f6d;margin-bottom:18px;justify-content:center;">
                Um novo link de confirmacao foi enviado.
            </div>
        @endif

        @if(session('email_delivery_error'))
            <div class="alert-erpro" style="background:#fff4e5;color:#9a5b00;margin-bottom:18px;justify-content:center;">
                Nao foi possivel enviar agora. Verifique a configuracao do Brevo ou tente reenviar em alguns instantes.
            </div>
        @endif

        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">Reenviar e-mail</button>
        </form>
        <form method="POST" action="{{ route('logout') }}" style="margin-top:10px;">
            @csrf
            <button type="submit" class="btn-outline-erpro" style="width:100%;justify-content:center;">Sair e usar outra conta</button>
        </form>
    </main>
</body>
</html>
