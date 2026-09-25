<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Portal de Atendimento - Login</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;">
    <main class="erpro-card" style="width:100%;max-width:420px;padding:30px;">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:22px;">
            <div class="sidebar-logo-icon">E</div>
            <div>
                <div style="font-size:18px;font-weight:800;color:#111827;">Portal de Atendimento</div>
                <div style="font-size:12.5px;color:#6b7280;">Central WhatsApp</div>
            </div>
        </div>

        <h1 style="font-size:22px;font-weight:800;margin-bottom:4px;">Entrar</h1>
        <p style="font-size:13.5px;color:#6b7280;margin-bottom:22px;">Acesse a central de atendimento da sua empresa.</p>

        @if($errors->any())
            <div class="alert-erpro alert-error-erpro" style="align-items:flex-start;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <div>
                    @foreach($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        @if(session('success'))
            <div class="alert-erpro" style="background:#e8f7f2;color:#087f6d;margin-bottom:18px;">{{ session('success') }}</div>
        @endif

        @if(session('email_delivery_error'))
            <div class="alert-erpro" style="background:#fff4e5;color:#9a5b00;margin-bottom:18px;">Sua senha foi alterada, mas não foi possível enviar o aviso de segurança por e-mail. Você já pode entrar normalmente.</div>
        @endif

        <form method="POST" action="{{ route('login.store') }}">
            @csrf
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" value="{{ old('email') }}" class="form-control-erpro" required autofocus>
            </div>
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">Senha</label>
                <input type="password" name="password" class="form-control-erpro" required>
            </div>
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;color:#6b7280;margin-bottom:18px;">
                <input type="checkbox" name="remember" value="1">
                Lembrar acesso
            </label>
            <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">
                <i class="bi bi-box-arrow-in-right"></i> Entrar
            </button>
        </form>

        <div style="margin-top:14px;">
            <a href="{{ route('password.request') }}" style="font-size:13px;color:#2563eb;text-decoration:none;">Esqueci minha senha</a>
        </div>

        <div style="font-size:13px;color:#6b7280;margin-top:20px;text-align:center;">
            Ainda nao possui conta? <a href="{{ route('register') }}" style="color:#087f6d;font-weight:700;text-decoration:none;">Criar empresa</a>
        </div>
    </main>
</body>
</html>
