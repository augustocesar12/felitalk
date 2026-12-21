<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', 'Meus materiais') — {{ $organization->name }}</title>
    @php
        $brand = data_get($organization->settings, 'digital_portal.color', '#135a9c');
        $brand = is_string($brand) && preg_match('/^#[0-9a-fA-F]{6}$/D', $brand) ? $brand : '#135a9c';
    @endphp
    <style>
        :root{--brand:{{ $brand }};--ink:#132539;--muted:#516277;--line:#dce5ed;--bg:#f3f6fa}
        *{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.55 system-ui,sans-serif}
        a{color:#075a9d;text-decoration:underline;text-underline-offset:3px}button,input{font:inherit}
        a:focus-visible,button:focus-visible,input:focus-visible,summary:focus-visible{outline:3px solid #168bd0;outline-offset:3px}
        h1,h2,h3,p{margin-top:0}h1{font-size:1.7rem;line-height:1.2}h2{font-size:1.15rem}h3{font-size:1rem}
        .bar{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.9rem clamp(1rem,4vw,3rem);background:#fff;border-bottom:3px solid var(--brand)}
        .brand{font-weight:800;letter-spacing:-.035em;color:var(--ink);font-size:1.25rem}.seller{display:block;font-size:.8rem;color:var(--muted);font-weight:500;letter-spacing:0}
        .panel{background:#fff;border:1px solid var(--line);border-radius:14px;padding:1.25rem;min-width:0}
        .button{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:.6rem 1rem;border:1px solid #135a9c;border-radius:8px;background:#135a9c;color:#fff;text-decoration:none;cursor:pointer;font-weight:650}
        .secondary{background:#fff;color:#135a9c}.muted{color:var(--muted);font-size:.9rem}.notice{padding:.9rem;background:#eef7ff;border-radius:8px;margin:1rem 0}.error{background:#fff0ed;color:#92331f}
        label{display:block;font-weight:650;margin-bottom:.35rem}input{width:100%;min-height:44px;padding:.6rem .75rem;border:1px solid #9aabba;border-radius:8px;color:var(--ink);background:#fff}
        .login{max-width:460px;margin:clamp(1rem,8vh,5rem) auto;padding:0 1rem}.login .panel{padding:clamp(1.25rem,5vw,2.5rem)}.login .button{width:100%;margin-top:1rem}
        .library{display:grid;grid-template-columns:minmax(235px,305px) minmax(0,1fr);gap:1rem;max-width:1540px;margin:1rem auto;padding:0 1rem}
        .sidebar{align-self:start}.sidebar ul{list-style:none;padding-left:0;margin:.5rem 0}.sidebar li{border-bottom:1px solid var(--line);padding:.65rem 0;overflow-wrap:anywhere}
        .sidebar details ul{padding-left:1rem;border-left:2px solid var(--line)}summary{cursor:pointer;font-weight:650}.entry{display:flex;justify-content:space-between;align-items:center;gap:.5rem}.entry a:first-child{font-weight:600}.entry a[aria-current="true"]{color:var(--ink);outline:2px solid var(--brand);outline-offset:4px;border-radius:3px}
        .pdf{font-size:.8rem;white-space:nowrap}.search{display:flex;gap:.4rem}.search input{min-width:0}.work{display:grid;gap:1rem}.viewer{width:100%;height:min(76vh,1050px);border:1px solid var(--line);border-radius:8px;background:var(--bg)}.toolbar{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:.8rem}.empty{padding:2rem 0;color:var(--muted)}.history{list-style:none;padding:0;margin:0}.history li{padding:.8rem 0;border-bottom:1px solid var(--line)}.history li:last-child{border-bottom:0}.history small{display:block;color:var(--muted)}.pagination{display:flex;gap:1rem;margin-top:1rem}
        @media(max-width:760px){.library{grid-template-columns:1fr}.bar{padding:.7rem 1rem}.panel{padding:1rem}.viewer{height:70vh}.sidebar li{padding:.85rem 0}}
    </style>
</head>
<body>
<header class="bar">
    <div class="brand">FeliTalk <span class="seller">{{ $organization->name }}</span></div>
    @yield('header-actions')
</header>
@yield('content')
</body>
</html>
