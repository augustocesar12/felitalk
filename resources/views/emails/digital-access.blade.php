<p>Olá, {{ $order->buyer_name }}.</p>
<p>Seu pagamento foi confirmado. Acesse os materiais do pedido {{ $order->public_id }} pelo portal permanente abaixo.</p>
@foreach($links as $link)
    <p><a href="{{ $link }}">Acessar meus materiais</a></p>
@endforeach
<p>Informe o e-mail utilizado na compra e confirme o acesso no seu e-mail. Guarde o endereço para acessar quando quiser.</p>
