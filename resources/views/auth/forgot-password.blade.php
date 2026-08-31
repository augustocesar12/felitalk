<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Portal Escolar - Redefinir senha</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;">
    <main class="erpro-card" style="width:100%;max-width:420px;padding:30px;">
        <h1 style="font-size:22px;font-weight:800;margin-bottom:4px;">Esqueci minha senha</h1>
        <p style="font-size:13.5px;color:#6b7280;margin-bottom:22px;">Informe seu e-mail para receber o link de redefinicao.</p>

        @if(session('success'))
            <div class="alert-erpro alert-success-erpro"><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
        @endif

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

        <form method="POST" action="{{ route('password.email') }}">
            @csrf
            <div style="margin-bottom:18px;">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" value="{{ old('email') }}" class="form-control-erpro" required autofocus>
            </div>
            <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">
                <i class="bi bi-envelope-check"></i> Enviar link
            </button>
        </form>

        <div style="margin-top:18px;">
            <a href="{{ route('login') }}" class="btn-outline-erpro" style="width:100%;justify-content:center;">
                <i class="bi bi-arrow-left"></i> Voltar para o login
            </a>
        </div>
    </main>
</body>
</html>
