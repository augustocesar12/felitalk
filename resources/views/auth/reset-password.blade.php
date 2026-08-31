<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Portal Escolar - Nova senha</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
</head>
<body class="auth-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fa;">
    <main class="erpro-card" style="width:100%;max-width:460px;padding:30px;">
        <h1 style="font-size:22px;font-weight:800;margin-bottom:4px;">Definir nova senha</h1>
        <p style="font-size:13.5px;color:#6b7280;margin-bottom:22px;">Cadastre uma senha para voltar a acessar o portal.</p>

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

        <form method="POST" action="{{ route('password.update') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">E-mail</label>
                <input type="email" name="email" value="{{ old('email', $email) }}" class="form-control-erpro" required>
            </div>
            <div style="margin-bottom:14px;">
                <label class="form-label-erpro">Nova senha</label>
                <input type="password" name="password" class="form-control-erpro" required>
            </div>
            <div style="margin-bottom:18px;">
                <label class="form-label-erpro">Confirmar nova senha</label>
                <input type="password" name="password_confirmation" class="form-control-erpro" required>
            </div>
            <button type="submit" class="btn-primary-erpro" style="width:100%;justify-content:center;">
                <i class="bi bi-shield-lock"></i> Atualizar senha
            </button>
        </form>
    </main>
</body>
</html>
