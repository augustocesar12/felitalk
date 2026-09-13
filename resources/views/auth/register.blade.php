<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Criar conta - Portal de Atendimento</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;padding:24px;">
    <main class="erpro-card" style="width:100%;max-width:480px;padding:30px;">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:22px;">
            <div class="sidebar-logo-icon">E</div>
            <div>
                <div style="font-size:18px;font-weight:800;color:#111827;">Portal de Atendimento</div>
                <div style="font-size:12.5px;color:#6b7280;">Sua central WhatsApp profissional</div>
            </div>
        </div>

        <h1 style="font-size:24px;font-weight:800;margin-bottom:5px;">Crie sua empresa</h1>
        <p style="font-size:13.5px;color:#6b7280;margin-bottom:22px;">Comece com seus dados. A conexao do WhatsApp sera guiada depois.</p>

        @if($errors->any())
            <div class="alert-erpro alert-error-erpro" style="align-items:flex-start;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <div>@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
            </div>
        @endif

        <form method="POST" action="{{ route('register.store') }}">
            @csrf
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">Nome da empresa</label>
                <input type="text" name="organization_name" value="{{ old('organization_name') }}" class="form-control-erpro" required autofocus autocomplete="organization">
            </div>
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">Seu nome</label>
                <input type="text" name="name" value="{{ old('name') }}" class="form-control-erpro" required autocomplete="name">
            </div>
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">E-mail profissional</label>
                <input type="email" name="email" value="{{ old('email') }}" class="form-control-erpro" required autocomplete="email">
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
                <div>
                    <label class="form-label-erpro">Senha</label>
                    <input type="password" name="password" class="form-control-erpro" required autocomplete="new-password">
                </div>
                <div>
                    <label class="form-label-erpro">Confirmar senha</label>
                    <input type="password" name="password_confirmation" class="form-control-erpro" required autocomplete="new-password">
                </div>
            </div>
            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;color:#6b7280;margin:18px 0;">
                <input type="checkbox" name="terms" value="1" @checked(old('terms')) style="margin-top:3px;">
                <span>Concordo com os termos de uso e com o tratamento dos dados necessario para operar a plataforma.</span>
            </label>
            <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">
                Criar minha conta <i class="bi bi-arrow-right"></i>
            </button>
        </form>

        <div style="font-size:13px;color:#6b7280;margin-top:20px;text-align:center;">
            Ja possui uma conta? <a href="{{ route('login') }}" style="color:#087f6d;font-weight:700;text-decoration:none;">Entrar</a>
        </div>
    </main>
</body>
</html>
