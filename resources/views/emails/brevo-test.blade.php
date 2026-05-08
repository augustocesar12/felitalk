<div style="font-family:Arial,sans-serif;color:#0f172a;line-height:1.6;">
    <h1 style="font-size:20px;margin-bottom:8px;">Teste de e-mail da instancia</h1>
    <p>Este e um teste da configuracao de e-mail da instancia <strong>{{ $instance->name }}</strong>.</p>
    <p>Se voce recebeu esta mensagem, o envio pelo Brevo esta funcional para esta configuracao.</p>
    <p style="font-size:12px;color:#64748b;">Instancia: {{ $instance->instance_key }}<br>Enviado em {{ now()->format('d/m/Y H:i') }}</p>
</div>
