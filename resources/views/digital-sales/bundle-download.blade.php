<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $name }}</title>
    <style>
        body{font:16px system-ui,sans-serif;background:#f3f6fa;color:#17243a;margin:0;padding:24px}
        main{max-width:640px;margin:6vh auto;background:white;border-radius:16px;padding:28px}
        a{display:block;padding:14px;margin:10px 0;background:#e8f0ff;color:#174487;border-radius:8px}
    </style>
</head>
<body><main>
    <h1>{{ $name }}</h1>
    <p>Selecione cada arquivo para baixar seu material.</p>
    @forelse($files as $file)
        <a href="{{ $file['url'] }}">{{ $file['name'] }} · Baixar PDF</a>
    @empty
        <p>Nenhum arquivo disponível. Entre em contato com a equipe.</p>
    @endforelse
</main></body>
</html>
