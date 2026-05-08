<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>{{ $headline }}</title>
</head>
<body style="margin:0;padding:0;background:#f8fafc;font-family:Arial,sans-serif;color:#0f172a;">
    <div style="max-width:680px;margin:0 auto;padding:24px;">
        <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:18px;padding:28px;">
            <div style="font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#64748b;">
                {{ $referenceCode }}
            </div>
            <h1 style="font-size:22px;line-height:1.35;margin:10px 0 8px;">{{ $headline }}</h1>
            <p style="margin:0 0 20px;font-size:14px;line-height:1.7;color:#475569;">
                Departamento destinatario: <strong>{{ $department->name }}</strong>
            </p>

            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:18px;margin-bottom:18px;">
                <div style="font-size:13px;color:#64748b;margin-bottom:6px;">Solicitante</div>
                <div style="font-size:16px;font-weight:700;">
                    {{ $conversation->requesterUser?->name ?? ($conversation->metadata['requester_name'] ?? 'Nao identificado') }}
                </div>
                @if($conversation->requesterUser?->email)
                    <div style="font-size:13px;color:#64748b;margin-top:4px;">{{ $conversation->requesterUser->email }}</div>
                @endif
            </div>

            <div style="margin-bottom:18px;">
                <div style="font-size:13px;color:#64748b;margin-bottom:6px;">Assunto</div>
                <div style="font-size:16px;font-weight:700;">{{ $conversation->subject ?: 'Solicitacao interna' }}</div>
            </div>

            <div style="margin-bottom:18px;">
                <div style="font-size:13px;color:#64748b;margin-bottom:6px;">Ultima mensagem</div>
                <div style="font-size:15px;line-height:1.7;background:#f8fafc;border-radius:14px;padding:16px;border:1px solid #e2e8f0;">
                    {{ $summary }}
                </div>
            </div>

            @if($reason)
                <div style="margin-bottom:18px;">
                    <div style="font-size:13px;color:#64748b;margin-bottom:6px;">Motivo informado</div>
                    <div style="font-size:15px;line-height:1.7;">{{ $reason }}</div>
                </div>
            @endif

            @if($actor)
                <div style="margin-bottom:18px;font-size:14px;color:#475569;">
                    Acao registrada por <strong>{{ $actor->name }}</strong>.
                </div>
            @endif

            @if($portalUrl)
                <a href="{{ $portalUrl }}" style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;padding:12px 18px;border-radius:12px;font-weight:700;">
                    Abrir no portal
                </a>
            @endif
        </div>
    </div>
</body>
</html>
