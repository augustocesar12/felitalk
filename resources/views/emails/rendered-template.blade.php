<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $templateSubject }}</title>
</head>
<body style="margin:0;padding:0;background:#eef2f7;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eef2f7;margin:0;padding:0;">
        <tr>
            <td align="center" style="padding:28px 14px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:680px;background:#ffffff;border-radius:22px;overflow:hidden;border:1px solid #dbe3ef;box-shadow:0 18px 45px rgba(15,23,42,.08);">
                    <tr>
                        <td style="padding:24px 28px;background:linear-gradient(135deg,#0f172a 0%,#1d4ed8 100%);color:#ffffff;">
                            <div style="font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;opacity:.82;">
                                {{ $brandName ?: config('app.name', 'Portal de Atendimento') }}
                            </div>
                            <div style="font-size:22px;line-height:1.3;font-weight:800;margin-top:8px;">
                                {{ $templateSubject }}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:30px 28px;font-size:15px;line-height:1.75;color:#334155;">
                            <div style="max-width:100%;">
                                {!! $templateHtml !!}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;color:#64748b;font-size:12px;line-height:1.6;">
                            Esta mensagem foi enviada automaticamente pelo portal. Se voce nao reconhece esta solicitacao, ignore este e-mail ou entre em contato com a organizacao.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
