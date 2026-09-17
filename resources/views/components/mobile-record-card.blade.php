@props(['title', 'subtitle' => null, 'status' => null])
<article {{ $attributes->class(['ft-mobile-record-card']) }}>
    <header><strong>{{ $title }}</strong>@if($status)<span class="ft-mobile-record-status">{{ $status }}</span>@endif</header>
    @if($subtitle)<p>{{ $subtitle }}</p>@endif
    <details>
        <summary>Ver detalhes e ações</summary>
        <div class="ft-mobile-record-details">{{ $slot }}</div>
    </details>
</article>
