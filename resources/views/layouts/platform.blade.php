<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Plataforma') · FeliTalk</title>
    <link href="{{ asset('css/platform.css') }}?v={{ filemtime(public_path('css/platform.css')) }}" rel="stylesheet">
</head>
<body>
<aside class="platform-nav">
    <a class="brand" href="{{ route('platform.dashboard') }}"><span class="brand-mark">F</span><span>FeliTalk<small>Administração da plataforma</small></span></a>
    <nav aria-label="Administração">
        <a href="{{ route('platform.dashboard') }}" @class(['active' => request()->routeIs('platform.dashboard')])>Visão geral</a>
        <a href="{{ route('platform.organizations') }}" @class(['active' => request()->routeIs('platform.organization*')])>Empresas</a>
        <a href="{{ route('platform.automations') }}" @class(['active' => request()->routeIs('platform.automations', 'platform.automations.guide')])>Automações</a>
        <a href="{{ route('platform.automations.deliveries') }}" @class(['active' => request()->routeIs('platform.automations.deliveries*')])>Entregas e alertas</a>
        <a href="{{ route('platform.operations') }}" @class(['active' => request()->routeIs('platform.operations')])>Diagnóstico e registros</a>
        <a href="{{ route('platform.audit') }}" @class(['active' => request()->routeIs('platform.audit')])>Auditoria de acessos</a>
        <a href="{{ route('platform.domains') }}" @class(['active' => request()->routeIs('platform.domains*')])>Domínios dos clientes</a>
        <a href="{{ route('platform.meta.edit') }}" @class(['active' => request()->routeIs('platform.meta.*')])>Meta WhatsApp</a>
        <a href="{{ route('platform.billing') }}" @class(['active' => request()->routeIs('platform.billing*')])>Planos e faturamento</a>
    </nav>
    <div class="nav-bottom"><strong>{{ auth()->user()->name }}</strong><span>Super admin</span>
        @if(auth()->user()->organization_id)<a href="{{ route('conversations.index') }}">Abrir minha operação</a>@endif
        <form method="POST" action="{{ route('logout') }}">@csrf<button class="secondary" type="submit">Sair da conta</button></form>
    </div>
</aside>
<main class="platform-main">
    <header class="page-heading"><div><span class="eyebrow">FeliTalk · Plataforma</span><h1>@yield('title')</h1><p>@yield('description')</p></div><span class="badge">Acesso restrito</span></header>
    @if(session('platform_view_id'))<div class="notice"><span>Existe uma visualização de tenant em andamento.</span><form method="POST" action="{{ route('platform.view.stop') }}">@csrf<button type="submit">Encerrar visualização</button></form></div>@endif
    @if(session('success'))<div class="notice">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="notice error" role="alert">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="notice error" role="alert">{{ $errors->first() }}</div>@endif
    @yield('content')
</main>
</body></html>
