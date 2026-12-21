@extends('digital-portal.layout')
@section('title', 'Minha conta')
@section('content')
<main class="login">
    <section class="panel">
        @if(session('status')) <div class="notice" role="status">{{ session('status') }}</div> @endif
        @if($errors->any()) <div class="notice error" role="alert">{{ $errors->first() }}</div> @endif
        @if($mode === 'activate')
            <h1>Crie sua senha</h1>
            <p class="muted">{{ $email }} · Seus materiais estarão sempre disponíveis nesta conta.</p>
            <form method="POST" action="{{ route('digital-portal.buyer.activate.submit', $organization->id) }}">
                @csrf
                @include('digital-portal.buyer-new-password')
                <button class="button" type="submit">Criar senha e acessar</button>
            </form>
        @elseif($mode === 'login')
            <h1>Entre na sua biblioteca</h1>
            <form method="POST" action="{{ route('digital-portal.buyer.login', $organization->id) }}">
                @csrf
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" autocomplete="username" value="{{ old('email') }}" required>
                <label for="password">Senha</label>
                <input id="password" type="password" name="password" autocomplete="current-password" required>
                <button class="button" type="submit">Entrar</button>
            </form>
            <p><a href="{{ route('digital-portal.buyer.forgot', $organization->id) }}">Esqueci minha senha</a></p>
        @elseif($mode === 'forgot')
            <h1>Recuperar senha</h1>
            <p class="muted">O código será enviado ao WhatsApp registrado na sua conta.</p>
            <form method="POST" action="{{ route('digital-portal.buyer.otp', $organization->id) }}">
                @csrf
                <label for="email">E-mail da compra</label>
                <input id="email" type="email" name="email" autocomplete="email" required>
                <button class="button" type="submit">Enviar código</button>
            </form>
        @else
            <h1>Defina uma nova senha</h1>
            <p class="muted">Informe o código de seis dígitos recebido pelo WhatsApp. Ele vale por 15 minutos.</p>
            <form method="POST" action="{{ route('digital-portal.buyer.reset.submit', $organization->id) }}">
                @csrf
                <label for="code">Código de segurança</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                @include('digital-portal.buyer-new-password')
                <button class="button" type="submit">Redefinir senha</button>
            </form>
            <p><a href="{{ route('digital-portal.buyer.forgot', $organization->id) }}">Solicitar novo código</a></p>
        @endif
        @if($mode !== 'login')
            <p><a href="{{ route('digital-portal.buyer.password', $organization->id) }}">Voltar ao login</a></p>
        @endif
    </section>
</main>
@endsection
