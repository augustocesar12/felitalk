<div style="font-family:Arial,sans-serif;color:#0f172a;line-height:1.6;">
    <h1 style="font-size:20px;margin-bottom:8px;">Seus acessos ao portal</h1>
    <p>Ola, <strong>{{ $user->name }}</strong>.</p>
    <p>Seu acesso ao portal de atendimento foi criado.</p>
    <p><strong>E-mail de acesso:</strong> {{ $user->email }}</p>
    <p><strong>Perfil:</strong> {{ \App\Models\User::roleLabel($user->role) }}</p>
    <p>Para definir ou redefinir sua senha, use o link abaixo:</p>
    <p><a href="{{ $setupUrl }}">{{ $setupUrl }}</a></p>
    <p style="font-size:12px;color:#64748b;">Se voce nao reconhece este cadastro, ignore esta mensagem.</p>
</div>
