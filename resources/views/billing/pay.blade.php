<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    @if(in_array($invoice->status, ['processing', 'pending'], true))<meta http-equiv="refresh" content="10">@endif
    <title>Pagamento {{ $invoice->number }} · FeliTalk</title>
    <style>
        body{margin:0;background:#f3f7f7;color:#15303a;font:16px/1.5 system-ui}.box{max-width:620px;margin:50px auto;background:#fff;border:1px solid #dce8e8;border-radius:18px;padding:30px}h1{margin-top:0}code{display:block;overflow-wrap:anywhere;background:#edf5f3;padding:16px;border-radius:10px}button{background:#088570;color:#fff;border:0;border-radius:9px;padding:12px 18px;font-weight:700;cursor:pointer}.paid{color:#08745f}.warning{color:#9a5a00}
    </style>
</head>
<body>
<main class="box">
    <p>FeliTalk · Assinatura</p>
    <h1>{{ $invoice->subscription->plan->name }}</h1>
    <p>Empresa: <strong>{{ $invoice->subscription->organization->name }}</strong><br>Fatura: {{ $invoice->number }}<br>Vencimento: {{ $invoice->due_at->format('d/m/Y H:i') }}</p>
    <h2>R$ {{ number_format($invoice->amount / 100, 2, ',', '.') }}</h2>
    @if($invoice->status === 'paid')
        <h2 class="paid">Pagamento confirmado</h2>
        <p>Pago em {{ $invoice->paid_at?->format('d/m/Y H:i') }}. Sua assinatura foi ativada automaticamente.</p>
    @elseif($invoice->status === 'pending' && $invoice->pix_copy_paste)
        <p>Copie o código PIX:</p>
        <code id="pix">{{ $invoice->pix_copy_paste }}</code>
        <p><button type="button" onclick="navigator.clipboard.writeText(document.getElementById('pix').textContent);this.textContent='PIX copiado'">Copiar PIX</button></p>
        <small>A página atualiza a cada 10 segundos. A confirmação ocorre automaticamente pelo processador de pagamento.</small>
    @elseif($invoice->status === 'processing')
        <h2 class="warning">Cobrança em processamento</h2><p>Aguarde alguns segundos; esta página será atualizada automaticamente.</p>
    @else
        <h2 class="warning">Cobrança indisponível</h2><p>Situação: {{ $invoice->status }}. Solicite uma nova cobrança ao suporte.</p>
    @endif
</main>
</body>
</html>
