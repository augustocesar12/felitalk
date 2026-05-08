<div style="font-family:Arial,sans-serif;color:#0f172a;line-height:1.6;">
    <h1 style="font-size:20px;margin-bottom:8px;">Redefinicao de senha</h1>
    <p>Ola, <strong>{{ $user->name }}</strong>.</p>
    <p>Recebemos uma solicitacao para redefinir sua senha no portal de atendimento.</p>
    <p>Use o link abaixo para cadastrar uma nova senha:</p>
    <p><a href="{{ $resetUrl }}">{{ $resetUrl }}</a></p>
    <p style="font-size:12px;color:#64748b;">Se voce nao solicitou esta alteracao, ignore esta mensagem.</p>
</div>
