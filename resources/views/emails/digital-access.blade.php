<p>Olá, {{ $order->buyer_name }}.</p>
<p>Seu pagamento foi confirmado. Use os links temporários abaixo para baixar os materiais do pedido {{ $order->public_id }}.</p>
<ul>
@foreach($links as $link)
    <li><a href="{{ $link }}">Baixar material</a></li>
@endforeach
</ul>
<p>Se os links expirarem, solicite um novo acesso à equipe.</p>
