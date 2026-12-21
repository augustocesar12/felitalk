@extends('digital-portal.layout')
@section('header-actions')
<form method="POST" action="{{ route('digital-portal.logout') }}">@csrf<button class="button secondary">Sair</button></form>
@endsection
@section('content')
<main class="library">
    <aside class="panel sidebar" aria-label="Biblioteca">
        <h1>Meus materiais</h1>
        <form method="GET" action="{{ route('digital-portal.materials') }}">
            <label for="q">Pesquisar materiais</label>
            <div class="search">
                <input id="q" type="search" name="q" value="{{ $search }}" maxlength="120" placeholder="Nome do material">
                <button class="button" type="submit">Buscar</button>
            </div>
        </form>
        @if($search !== '') <p><a href="{{ route('digital-portal.materials') }}">Limpar pesquisa</a></p> @endif
        <ul>
        @forelse($links as $link)
            <li>
                @if($link['bundle'])
                    <details open>
                        <summary>{{ $link['name'] }} <span class="muted">· Combo</span></summary>
                        <ul>
                        @foreach($link['children'] as $child)
                            <li class="entry">
                                <a href="{{ route('digital-portal.materials', ['material' => $child['key'], 'q' => $search]) }}" @if(($selected['key'] ?? null) === $child['key']) aria-current="true" @endif>{{ $child['name'] }}</a>
                                <a class="pdf" href="{{ $child['url'] }}" target="_blank" rel="noopener" aria-label="Abrir PDF: {{ $child['name'] }}">PDF</a>
                            </li>
                        @endforeach
                        </ul>
                    </details>
                @else
                    <div class="entry">
                        <a href="{{ route('digital-portal.materials', ['material' => $link['key'], 'q' => $search]) }}" @if(($selected['key'] ?? null) === $link['key']) aria-current="true" @endif>{{ $link['name'] }}</a>
                        <a class="pdf" href="{{ $link['url'] }}" target="_blank" rel="noopener" aria-label="Abrir PDF: {{ $link['name'] }}">PDF</a>
                    </div>
                @endif
                <span class="muted">{{ $link['date'] }}</span>
            </li>
        @empty
            <li class="muted">{{ $search !== '' ? 'Nenhum material encontrado.' : 'Nenhum material disponível.' }}</li>
        @endforelse
        </ul>
    </aside>
    <div class="work">
        <section class="panel" aria-label="Leitura">
            @if($selected)
                <h2>{{ $selected['name'] }}</h2>
                <div class="toolbar">
                    <a class="button" href="{{ $selected['url'] }}" target="_blank" rel="noopener">Abrir ou baixar PDF</a>
                    <a class="button secondary" href="{{ $selected['url'] }}" target="_blank" rel="noopener">Abrir em nova guia</a>
                </div>
                <iframe class="viewer" src="{{ $selected['url'] }}" title="PDF: {{ $selected['name'] }}" referrerpolicy="no-referrer"></iframe>
                <p class="muted">Se o leitor do dispositivo não abrir o material, use uma das opções acima.</p>
            @else
                <h2>Biblioteca</h2>
                <p class="empty">Selecione um material para iniciar a leitura.</p>
            @endif
        </section>
        <section class="panel">
            <h2>Histórico de compras</h2>
            <ul class="history">
                @forelse($orders as $order)
                    <li>
                        <strong>{{ $order->items->pluck('product_name')->implode(', ') }}</strong>
                        <small>Pedido #{{ $order->id }} · {{ $order->created_at?->format('d/m/Y') }} · {{ ['paid' => 'Pago', 'pending' => 'Pendente', 'reversed' => 'Estornado'][$order->status] ?? 'Em análise' }}</small>
                        <span>R$ {{ number_format($order->total_cents / 100, 2, ',', '.') }}</span>
                    </li>
                @empty
                    <li class="muted">Nenhuma compra registrada.</li>
                @endforelse
            </ul>
            @if($orders->hasPages())
                <nav class="pagination" aria-label="Páginas do histórico">
                    @if($orders->previousPageUrl()) <a href="{{ $orders->previousPageUrl() }}">Anterior</a> @endif
                    @if($orders->nextPageUrl()) <a href="{{ $orders->nextPageUrl() }}">Próxima</a> @endif
                </nav>
            @endif
        </section>
        @php($support = data_get($organization->settings, 'digital_portal.support_email'))
        @if(is_string($support) && filter_var($support, FILTER_VALIDATE_EMAIL))
            <section class="panel"><h2>Precisa de ajuda?</h2><a href="mailto:{{ $support }}">Falar com a empresa</a></section>
        @endif
    </div>
</main>
@endsection
