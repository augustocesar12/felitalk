<div style="font-family:Arial,sans-serif;color:#0f172a;line-height:1.6;max-width:600px;margin:0 auto;">
    <div style="padding:22px 24px;background:#087f6d;color:#fff;border-radius:14px 14px 0 0;">
        <strong style="font-size:20px;">{{ config('app.name') }}</strong>
    </div>
    <div style="padding:26px 24px;border:1px solid #dbe4e8;border-top:0;border-radius:0 0 14px 14px;">
        <h1 style="font-size:22px;margin:0 0 10px;">Confirme seu e-mail</h1>
        <p>Ola, <strong>{{ $user->name }}</strong>.</p>
        <p>Sua empresa foi criada. Confirme este endereco para ativar a conta e seguir para a conexao do WhatsApp.</p>
        <p style="margin:24px 0;">
            <a href="{{ $verificationUrl }}" style="display:inline-block;padding:12px 20px;background:#087f6d;color:#fff;text-decoration:none;border-radius:9px;font-weight:700;">Confirmar meu e-mail</a>
        </p>
        <p style="font-size:12px;color:#64748b;">Se voce nao criou esta conta, ignore esta mensagem.</p>
    </div>
</div>
