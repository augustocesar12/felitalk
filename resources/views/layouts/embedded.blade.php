<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>Atendimento integrado</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}?v={{ filemtime(public_path('css/painel.css')) }}" rel="stylesheet">
    <link href="{{ asset('css/embedded.css') }}?v={{ filemtime(public_path('css/embedded.css')) }}" rel="stylesheet">
</head>
<body class="conversation-workspace embedded-workspace">
    <main id="embeddedMain">@yield('content')</main>
    <div id="embedAccessNotice" class="embed-access-notice" role="alert" hidden><strong>Acesso encerrado</strong><p>A sessão expirou ou a permissão mudou. Reabra o atendimento pelo sistema de origem.</p></div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="{{ asset('js/conversation-sync.js') }}?v={{ filemtime(public_path('js/conversation-sync.js')) }}"></script>
    <script>
        window.erproLabels = {conversationStatuses: @json(\App\Models\Conversation::statusOptions())};
        document.getElementById('embedContextToggle')?.addEventListener('click', function () {
            const opened = document.body.classList.toggle('embed-context-open');
            this.setAttribute('aria-expanded', String(opened));
        });
        const embedParentOrigin = @json($embeddedGrant->parent_origin);
        window.etecEmbedEnded = false;
        window.checkEmbeddedAccess = function (response) {
            if (![401,403,419].includes(response.status)) return;
            window.etecEmbedEnded = true;
            document.getElementById('embeddedMain').inert = true;
            document.getElementById('embedAccessNotice').hidden = false;
            if (window.parent !== window) window.parent.postMessage({type:'etec-pro.access-ended'}, embedParentOrigin);
        };
        if (window.parent !== window) window.parent.postMessage({type:'etec-pro.ready', conversationId: @json($conversation->id)}, embedParentOrigin);
    </script>
    @stack('scripts')
</body>
</html>
