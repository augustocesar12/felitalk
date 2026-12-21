@extends('digital-portal.layout')
@section('title', 'Entrar')
@section('content')
<main class="login">
    <section class="panel">
        <h1>Seus materiais, em um só lugar</h1>
        <p class="muted">Entre com o e-mail informado na compra ou na cortesia.</p>
        @if(session('status')) <div class="notice" role="status">{{ session('status') }}</div> @endif
        @if($errors->any()) <div class="notice error" role="alert">{{ $errors->first() }}</div> @endif
        <form method="POST" action="{{ route('digital-portal.request', $organization->id) }}">
            @csrf
            <label for="email">E-mail da compra</label>
            <input id="email" name="email" type="email" autocomplete="email" maxlength="255" required value="{{ old('email') }}" placeholder="voce@exemplo.com">
            <button class="button" type="submit">Receber link de acesso</button>
        </form>
    </section>
</main>
@endsection
