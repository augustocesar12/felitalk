<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>FeliTalk - @yield('title', 'Painel')</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}?v={{ filemtime(public_path('css/painel.css')) }}" rel="stylesheet">
    @stack('head-scripts')
    @stack('styles')
</head>
@php
    $activeTutorialPayload = auth()->check() && ! request()->attributes->has('platform_view')
        ? app(\App\Services\Tutorial\TutorialProgressService::class)->currentPayload(auth()->user(), request()->route()?->getName())
        : null;
@endphp
<body class="@yield('body-class') {{ request()->routeIs('reports.*') ? 'reports-workspace' : '' }} {{ request()->routeIs('settings.*', 'profile.*') ? 'settings-workspace' : '' }} {{ request()->routeIs('tickets.*', 'inventory.*', 'conversations.attachments.*', 'admin.conversation-context-search.*') ? 'module-workspace' : '' }}">
    @include('platform.preview-banner')
    @include('layouts.partials.sidebar')
    <div id="sidebar-overlay" onclick="closeSidebar()"></div>

    <div id="main-wrapper">
        @include('layouts.partials.header')

        <main id="main-content">
            @if(session('success'))
                <div class="alert-erpro alert-success-erpro"><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
            @endif
            @if(session('warning'))
                <div class="alert-erpro alert-warning-erpro"><i class="bi bi-exclamation-triangle-fill"></i> {{ session('warning') }}</div>
            @endif
            @if(session('error'))
                <div class="alert-erpro alert-error-erpro"><i class="bi bi-exclamation-circle-fill"></i> {{ session('error') }}</div>
            @endif
            @if($errors->any())
                <div class="alert-erpro alert-error-erpro" style="align-items:flex-start;">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <div>
                        <strong>Corrija os erros abaixo:</strong>
                        @foreach($errors->all() as $err)
                            <div>{{ $err }}</div>
                        @endforeach
                    </div>
                </div>
            @endif

            @yield('content')
        </main>

        @include('layouts.partials.footer')
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="{{ asset('js/conversation-sync.js') }}?v={{ filemtime(public_path('js/conversation-sync.js')) }}"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ asset('js/datatable-ptbr.js') }}"></script>
    <style>
        .tutorial-highlight-target {
            position: relative;
            z-index: 1061 !important;
            border-radius: 14px;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.92), 0 0 0 9999px rgba(15, 23, 42, 0.58);
            transition: box-shadow 0.18s ease;
        }

        .tutorial-popover {
            position: fixed;
            z-index: 1062;
            width: min(360px, calc(100vw - 24px));
            background: #ffffff;
            border: 1px solid rgba(148, 163, 184, 0.35);
            border-radius: 18px;
            box-shadow: 0 24px 80px rgba(15, 23, 42, 0.25);
            padding: 20px;
        }

        .tutorial-popover-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 10px;
        }

        .tutorial-popover-title {
            margin: 0;
            font-size: 1rem;
            font-weight: 700;
            color: #0f172a;
        }

        .tutorial-popover-close {
            border: 0;
            background: transparent;
            color: #64748b;
            font-size: 1rem;
            line-height: 1;
            padding: 4px;
        }

        .tutorial-popover-description {
            color: #475569;
            font-size: 0.95rem;
            line-height: 1.55;
            margin-bottom: 16px;
        }

        .tutorial-popover-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .tutorial-popover-progress {
            color: #64748b;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .tutorial-popover-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .tutorial-popover-actions-start {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .tutorial-launcher-btn {
            position: fixed;
            right: 22px;
            bottom: 22px;
            z-index: 1058;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            border: 0;
            border-radius: 999px;
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #ffffff;
            font-weight: 700;
            padding: 12px 18px;
            box-shadow: 0 18px 42px rgba(37, 99, 235, 0.32);
        }

        .tutorial-launcher-btn:hover {
            background: linear-gradient(135deg, #1d4ed8, #1e40af);
            color: #ffffff;
        }

        .tutorial-launcher-btn[data-tutorial-completed="1"] {
            background: linear-gradient(135deg, #0f766e, #0f766e);
            box-shadow: 0 18px 42px rgba(15, 118, 110, 0.25);
        }

        @media (max-width: 768px) {
            .tutorial-popover {
                width: calc(100vw - 20px);
                left: 10px !important;
                right: 10px !important;
            }

            .tutorial-launcher-btn {
                right: 14px;
                left: 14px;
                bottom: 14px;
                justify-content: center;
            }
        }
    </style>
    <script>
        window.erproLabels = {
            conversationStatuses: @json(\App\Models\Conversation::statusOptions()),
        };
        window.erproFlash = {
            success: @json(session('success')),
            warning: @json(session('warning')),
            error: @json(session('error')),
            errors: @json($errors->all()),
        };
        window.erproTutorial = {
            enabled: @json((bool) (config('tutorials.enabled', false) && (auth()->user()?->tutorials_enabled ?? true) && (auth()->user()?->organization?->tutorialsEnabled() ?? true))),
            payload: @json($activeTutorialPayload),
            progressUrlTemplate: @json(route('tutorials.progress.update', ['tutorialKey' => '__TUTORIAL__'])),
        };

        function initializeErproSelect2(scope = document) {
            if (!window.jQuery || !jQuery.fn.select2) {
                return;
            }

            jQuery(scope).find('select').each(function () {
                if (this.dataset.noSelect2 === 'true') return;
                if (this.closest('.dataTables_length')) return;
                if (jQuery(this).data('select2')) return;

                const isMultiple = this.multiple;
                const placeholder = this.dataset.placeholder || 'Selecione...';
                const modal = jQuery(this).closest('.modal');

                jQuery(this).select2({
                    width: '100%',
                    placeholder,
                    allowClear: !isMultiple && this.querySelector('option[value=""]') !== null,
                    tags: this.dataset.tags === 'true',
                    dropdownParent: modal.length ? modal : jQuery(document.body),
                    language: {
                        noResults: function () { return 'Nenhum resultado encontrado'; },
                        searching: function () { return 'Buscando...'; },
                        inputTooShort: function () { return 'Digite mais caracteres'; },
                    },
                });
            });
        }

        function isDesktopSidebar() {
            return window.innerWidth > 768;
        }

        function syncSidebarToggleState() {
            const toggleButton = document.querySelector('.sidebar-toggle-btn');
            if (!toggleButton) return;

            const isHiddenDesktop = document.body.classList.contains('sidebar-hidden') && isDesktopSidebar();
            const isOpenMobile = document.getElementById('sidebar')?.classList.contains('open') && !isDesktopSidebar();
            toggleButton.setAttribute('aria-expanded', isOpenMobile ? 'true' : 'false');
            toggleButton.setAttribute('aria-pressed', isHiddenDesktop ? 'true' : 'false');
            toggleButton.title = isHiddenDesktop ? 'Exibir menu lateral' : 'Ocultar menu lateral';
        }

        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebar-overlay');

            if (isDesktopSidebar()) {
                const willHide = !document.body.classList.contains('sidebar-hidden');
                document.body.classList.toggle('sidebar-hidden', willHide);
                localStorage.setItem('erpro.sidebarHidden', willHide ? '1' : '0');
                sidebar.classList.remove('open');
                overlay.classList.remove('active');
                syncSidebarToggleState();
                return;
            }

            sidebar.classList.toggle('open');
            overlay.classList.toggle('active');
            document.body.classList.toggle('sidebar-mobile-open', sidebar.classList.contains('open'));
            syncSidebarToggleState();
        }

        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('open');
            document.getElementById('sidebar-overlay').classList.remove('active');
            document.body.classList.remove('sidebar-mobile-open');
            syncSidebarToggleState();
        }

        function applySidebarPreference() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebar-overlay');
            const hidden = localStorage.getItem('erpro.sidebarHidden') === '1';

            if (isDesktopSidebar()) {
                document.body.classList.toggle('sidebar-hidden', hidden);
                document.body.classList.remove('sidebar-mobile-open');
                sidebar.classList.remove('open');
                overlay.classList.remove('active');
            } else {
                document.body.classList.remove('sidebar-hidden');
                document.body.classList.remove('sidebar-mobile-open');
                sidebar.classList.remove('open');
                overlay.classList.remove('active');
            }

            syncSidebarToggleState();
        }

        function showErproFlashNotifications() {
            if (typeof Swal === 'undefined') {
                return;
            }

            const flash = window.erproFlash || {};
            const alerts = [];

            if (flash.success) {
                alerts.push({ icon: 'success', title: 'Sucesso', text: flash.success, toast: true });
            }

            if (flash.warning) {
                alerts.push({ icon: 'warning', title: 'Atencao', text: flash.warning, toast: true });
            }

            if (flash.error) {
                alerts.push({ icon: 'error', title: 'Erro', text: flash.error, toast: false });
            }

            if (Array.isArray(flash.errors) && flash.errors.length > 0) {
                alerts.push({
                    icon: 'error',
                    title: 'Corrija os erros abaixo',
                    html: '<div style="text-align:left;">' + flash.errors.map((error) => `<div>${error}</div>`).join('') + '</div>',
                    toast: false,
                });
            }

            document.querySelectorAll('.alert-erpro').forEach((alert) => {
                alert.style.display = alerts.length ? 'none' : '';
            });

            alerts.forEach((alert, index) => {
                setTimeout(() => {
                    if (alert.toast) {
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: alert.icon,
                            title: alert.text || alert.title,
                            showConfirmButton: false,
                            timer: 3200,
                            timerProgressBar: true,
                        });
                        return;
                    }

                    Swal.fire({
                        icon: alert.icon,
                        title: alert.title,
                        text: alert.text,
                        html: alert.html,
                        confirmButtonText: 'Ok',
                        confirmButtonColor: '#2563eb',
                    });
                }, index * 120);
            });
        }

        function bindSweetAlertConfirmations(scope = document) {
            scope.querySelectorAll('form[data-swal-confirm]').forEach((form) => {
                if (form.dataset.swalBound === '1') return;
                form.dataset.swalBound = '1';

                form.addEventListener('submit', function (event) {
                    if (form.dataset.swalConfirmed === '1' || typeof Swal === 'undefined') {
                        form.dataset.swalConfirmed = '0';
                        return;
                    }

                    event.preventDefault();

                    Swal.fire({
                        icon: form.dataset.swalIcon || 'warning',
                        title: form.dataset.swalTitle || 'Confirmar acao',
                        text: form.dataset.swalText || 'Deseja continuar?',
                        showCancelButton: true,
                        confirmButtonText: form.dataset.swalConfirmButton || 'Sim, continuar',
                        cancelButtonText: form.dataset.swalCancelButton || 'Cancelar',
                        confirmButtonColor: form.dataset.swalConfirmColor || '#2563eb',
                        cancelButtonColor: '#94a3b8',
                        reverseButtons: true,
                    }).then((result) => {
                        if (result.isConfirmed) {
                            form.dataset.swalConfirmed = '1';
                            form.requestSubmit ? form.requestSubmit() : form.submit();
                        }
                    });
                });
            });
        }

        function cleanupOrphanedModalBackdrops() {
            const openModals = document.querySelectorAll('.modal.show').length;

            if (openModals > 0) {
                return;
            }

            document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('padding-right');
            document.body.style.removeProperty('overflow');
        }

        function observeBackdropLeaks() {
            if (!window.MutationObserver || document.body.dataset.backdropObserverBound === '1') {
                return;
            }

            document.body.dataset.backdropObserverBound = '1';

            const observer = new MutationObserver(function (mutations) {
                const shouldCheck = mutations.some((mutation) =>
                    Array.from(mutation.addedNodes).some((node) =>
                        node.nodeType === 1
                        && (
                            node.classList?.contains('modal-backdrop')
                            || node.classList?.contains('offcanvas-backdrop')
                        )
                    )
                );

                if (!shouldCheck) {
                    return;
                }

                setTimeout(cleanupOrphanedModalBackdrops, 30);
            });

            observer.observe(document.body, {
                childList: true,
                subtree: false,
            });
        }

        function initializeErproDatatables(scope = document) {
            function prepareMobileRecordLabels(table) {
                const labels = Array.from(table.querySelectorAll('thead th')).map((header) => header.textContent.trim());
                table.querySelectorAll('tbody tr').forEach((row) => {
                    if (row.classList.contains('child')) return;
                    Array.from(row.children).forEach((cell, index) => {
                        if (cell.tagName === 'TD' && !cell.hasAttribute('data-label') && !cell.hasAttribute('colspan')) {
                            cell.setAttribute('data-label', labels[index] || 'Detalhe');
                        }
                    });
                });
            }

            scope.querySelectorAll('.reports-table-card table, .attachments-table-card table').forEach((table) => {
                table.classList.add('ft-mobile-stacked-table');
                prepareMobileRecordLabels(table);
            });

            if (!window.jQuery || !jQuery.fn.DataTable) {
                initializeErproSelect2(scope);
                return;
            }

            function normalizeTableHeader(value) {
                return String(value || '')
                    .normalize('NFD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .toLowerCase()
                    .replace(/\s+/g, ' ')
                    .trim();
            }

            function prepareResponsiveColumns(table) {
                if (table.dataset.mobileColumnsPrepared === '1') return;
                table.dataset.mobileColumnsPrepared = '1';
                const compactMobile = table.dataset.mobileMode === 'compact';

                const essentialPatterns = [
                    /^id$/,
                    /codigo/,
                    /protocolo/,
                    /requisicao/,
                    /solicitacao/,
                    /chamado/,
                    /ticket/,
                    /atendimento/,
                    /arquivo/,
                    /^nome$/,
                    /cliente/,
                    /contato/,
                    /departamento/,
                    /status/,
                    /situacao/,
                    /acoes/,
                ];

                const headers = Array.from(table.querySelectorAll('thead th'));
                headers.forEach((header, index) => {
                    const label = normalizeTableHeader(header.textContent);
                    const isFirst = index === 0;
                    const isLast = index === headers.length - 1;
                    const isEssential = table.classList.contains('ft-mobile-stacked-table')
                        || (compactMobile ? (isFirst || isLast) : (isFirst || isLast || essentialPatterns.some((pattern) => pattern.test(label))));

                    header.classList.add(isEssential ? 'all' : 'desktop');
                });
            }

            jQuery(scope).find('.js-erpro-datatable').each(function () {
                if (! jQuery.fn.DataTable.isDataTable(this)) {
                    // DataTables nao aceita linhas vazias com colspan no tbody.
                    // Mantemos a tabela nativa nesses estados para evitar erro no navegador.
                    if (this.querySelector('tbody td[colspan]')) {
                        return;
                    }

                    this.style.width = '100%';
                    this.style.minWidth = '0';
                    this.classList.add('nowrap');
                    prepareResponsiveColumns(this);

                    const mode = this.dataset.datatableMode || 'simple';
                    const pageLength = Number(this.dataset.pageLength || 10);
                    const searching = this.dataset.searching === undefined
                        ? mode === 'full'
                        : this.dataset.searching === 'true';
                    const lengthChange = this.dataset.lengthChange === undefined
                        ? mode === 'full'
                        : this.dataset.lengthChange === 'true';
                    const paging = this.dataset.paging === undefined
                        ? mode === 'full'
                        : this.dataset.paging === 'true';
                    const info = this.dataset.info === undefined
                        ? mode === 'full'
                        : this.dataset.info === 'true';
                    const serverSide = this.dataset.serverSide === 'true';
                    const dataTableOptions = {
                        paging: paging,
                        info: info,
                        searching: searching,
                        pageLength: pageLength,
                        lengthChange: lengthChange,
                        autoWidth: false,
                        scrollX: false,
                        responsive: {
                            details: {
                                type: 'inline',
                                target: 0
                            }
                        },
                        language: window.DataTablePtBR || {},
                        order: [],
                        // DataTables 1.13 espera null (nao undefined) quando as
                        // colunas devem ser inferidas diretamente do thead.
                        columns: null,
                        columnDefs: [
                            { orderable: false, targets: 'no-sort' }
                        ]
                    };

                    if (this.classList.contains('ft-mobile-stacked-table')) {
                        dataTableOptions.drawCallback = () => prepareMobileRecordLabels(this);
                    }

                    if (serverSide) {
                        dataTableOptions.processing = true;
                        dataTableOptions.serverSide = true;
                        dataTableOptions.ajax = this.dataset.ajaxUrl;
                        dataTableOptions.columns = Array.from(this.querySelectorAll('thead th')).map((header) => ({
                            data: header.dataset.column,
                            name: header.dataset.column,
                            orderable: header.dataset.orderable !== 'false',
                            searchable: header.dataset.searchable !== 'false',
                        }));
                    }

                    jQuery(this).DataTable(dataTableOptions);
                    if (this.classList.contains('ft-mobile-stacked-table')) prepareMobileRecordLabels(this);
                }
            });

            initializeErproSelect2(scope);
        }

        window.initializeErproDatatables = initializeErproDatatables;

        function initializeTutorialGuide() {
            const config = window.erproTutorial || {};
            if (config.enabled === false) {
                return;
            }

            const payload = config.payload;

            if (!payload || !payload.tutorial || !Array.isArray(payload.tutorial.steps) || payload.tutorial.steps.length === 0) {
                return;
            }

            const tutorial = payload.tutorial;
            const progress = payload.progress || {};
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            const progressUrl = String(config.progressUrlTemplate || '').replace('__TUTORIAL__', tutorial.key);

            let currentStepIndex = Number.isInteger(progress.current_step_index)
                ? progress.current_step_index
                : parseInt(progress.current_step_index || 0, 10) || 0;
            let currentStatus = progress.status || 'not_started';
            let activeTarget = null;
            let launcherButton = null;
            let popoverElement = null;

            function clampStepIndex(index) {
                return Math.max(0, Math.min(index, tutorial.steps.length - 1));
            }

            function resolveTarget(step) {
                if (!step || !step.selector) {
                    return null;
                }

                return document.querySelector(step.selector);
            }

            function removeHighlight() {
                if (activeTarget) {
                    activeTarget.classList.remove('tutorial-highlight-target');
                    activeTarget = null;
                }
            }

            function closeTutorial() {
                removeHighlight();

                if (popoverElement) {
                    popoverElement.remove();
                    popoverElement = null;
                }
            }

            async function tutorialRequest(action, stepIndex = null) {
                if (!progressUrl || !csrfToken) {
                    return null;
                }

                const response = await fetch(progressUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        action,
                        step_index: stepIndex,
                    }),
                });

                if (!response.ok) {
                    throw new Error('Falha ao atualizar progresso do tutorial.');
                }

                return response.json();
            }

            function refreshLauncherState() {
                if (!launcherButton) {
                    return;
                }

                const isCompleted = currentStatus === 'completed';
                launcherButton.dataset.tutorialCompleted = isCompleted ? '1' : '0';
                launcherButton.innerHTML = isCompleted
                    ? '<i class="bi bi-arrow-repeat"></i> Rever tutorial'
                    : '<i class="bi bi-mortarboard"></i> Tutorial guiado';
            }

            function placePopover(target, element, placement) {
                if (!target) {
                    element.style.top = '50%';
                    element.style.left = '50%';
                    element.style.transform = 'translate(-50%, -50%)';
                    return;
                }

                element.style.removeProperty('transform');
                const rect = target.getBoundingClientRect();
                const popoverRect = element.getBoundingClientRect();
                const gutter = 14;
                const viewportWidth = window.innerWidth;
                const viewportHeight = window.innerHeight;

                let top = rect.bottom + gutter;
                let left = rect.left;

                if (placement === 'top') {
                    top = rect.top - popoverRect.height - gutter;
                } else if (placement === 'right') {
                    top = rect.top;
                    left = rect.right + gutter;
                } else if (placement === 'left') {
                    top = rect.top;
                    left = rect.left - popoverRect.width - gutter;
                }

                if (left + popoverRect.width > viewportWidth - 10) {
                    left = viewportWidth - popoverRect.width - 10;
                }

                if (left < 10) {
                    left = 10;
                }

                if (top + popoverRect.height > viewportHeight - 10) {
                    top = viewportHeight - popoverRect.height - 10;
                }

                if (top < 10) {
                    top = 10;
                }

                element.style.top = `${top}px`;
                element.style.left = `${left}px`;
            }

            function renderStep() {
                closeTutorial();

                const step = tutorial.steps[clampStepIndex(currentStepIndex)];
                const target = resolveTarget(step);

                if (target) {
                    activeTarget = target;
                    activeTarget.classList.add('tutorial-highlight-target');
                    activeTarget.scrollIntoView({
                        behavior: 'smooth',
                        block: 'center',
                        inline: 'center',
                    });
                }

                popoverElement = document.createElement('div');
                popoverElement.className = 'tutorial-popover';
                popoverElement.innerHTML = `
                    <div class="tutorial-popover-header">
                        <div>
                            <h3 class="tutorial-popover-title">${step.title || tutorial.title}</h3>
                        </div>
                        <button type="button" class="tutorial-popover-close" data-tutorial-action="dismiss" aria-label="Fechar tutorial">
                            <i class="bi bi-x-lg"></i>
                        </button>
                    </div>
                    <div class="tutorial-popover-description">${step.body || ''}${target ? '' : '<br><br><strong>Observacao:</strong> este passo nao encontrou o bloco esperado na tela atual, mas voce pode concluir ou seguir normalmente.'}</div>
                    <div class="tutorial-popover-footer">
                        <div class="tutorial-popover-actions-start">
                            <button type="button" class="btn btn-light btn-sm" data-tutorial-action="dismiss">Fechar</button>
                            <button type="button" class="btn btn-success btn-sm" data-tutorial-action="complete">Concluir</button>
                        </div>
                        <div class="tutorial-popover-progress">Passo ${clampStepIndex(currentStepIndex) + 1} de ${tutorial.steps.length}</div>
                        <div class="tutorial-popover-actions">
                            <button type="button" class="btn btn-light btn-sm" data-tutorial-action="prev" ${currentStepIndex === 0 ? 'disabled' : ''}>Anterior</button>
                            <button type="button" class="btn btn-primary btn-sm" data-tutorial-action="next">${currentStepIndex >= tutorial.steps.length - 1 ? 'Concluir' : 'Proximo'}</button>
                        </div>
                    </div>
                `;

                document.body.appendChild(popoverElement);
                placePopover(target, popoverElement, step.placement || 'bottom');
            }

            async function openTutorial(fromLauncher = false) {
                try {
                    if (fromLauncher && ['completed', 'dismissed'].includes(currentStatus)) {
                        await tutorialRequest('reset', 0);
                        currentStatus = 'not_started';
                        currentStepIndex = 0;
                    }

                    if (currentStatus === 'not_started') {
                        await tutorialRequest('start', currentStepIndex);
                        currentStatus = 'in_progress';
                    }

                    refreshLauncherState();
                    renderStep();
                } catch (error) {
                    console.error(error);
                }
            }

            launcherButton = document.createElement('button');
            launcherButton.type = 'button';
            launcherButton.className = 'tutorial-launcher-btn';
            launcherButton.addEventListener('click', function () {
                openTutorial(true);
            });
            document.body.appendChild(launcherButton);
            refreshLauncherState();

            document.addEventListener('click', async function (event) {
                const actionTrigger = event.target.closest('[data-tutorial-action]');

                if (!actionTrigger) {
                    return;
                }

                const action = actionTrigger.dataset.tutorialAction;

                try {
                    if (action === 'dismiss') {
                        await tutorialRequest('dismiss', currentStepIndex);
                        currentStatus = 'dismissed';
                        closeTutorial();
                        refreshLauncherState();
                        return;
                    }

                    if (action === 'complete') {
                        await tutorialRequest('complete', currentStepIndex);
                        currentStatus = 'completed';
                        closeTutorial();
                        refreshLauncherState();
                        return;
                    }

                    if (action === 'prev') {
                        currentStepIndex = clampStepIndex(currentStepIndex - 1);
                        await tutorialRequest('step', currentStepIndex);
                        currentStatus = 'in_progress';
                        renderStep();
                        refreshLauncherState();
                        return;
                    }

                    if (action === 'next') {
                        if (currentStepIndex >= tutorial.steps.length - 1) {
                            await tutorialRequest('complete', currentStepIndex);
                            currentStatus = 'completed';
                            closeTutorial();
                            refreshLauncherState();
                            return;
                        }

                        currentStepIndex = clampStepIndex(currentStepIndex + 1);
                        await tutorialRequest('step', currentStepIndex);
                        currentStatus = 'in_progress';
                        renderStep();
                        refreshLauncherState();
                    }
                } catch (error) {
                    console.error(error);
                }
            });

            window.addEventListener('resize', function () {
                if (!popoverElement || !activeTarget) {
                    return;
                }

                placePopover(activeTarget, popoverElement, tutorial.steps[clampStepIndex(currentStepIndex)]?.placement || 'bottom');
            });

            if (tutorial.auto_launch && ['not_started', 'in_progress'].includes(currentStatus)) {
                setTimeout(() => openTutorial(false), 350);
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            applySidebarPreference();
            window.addEventListener('resize', applySidebarPreference);
            document.querySelectorAll('#sidebar a').forEach(function (link) {
                link.addEventListener('click', function () {
                    if (!isDesktopSidebar()) closeSidebar();
                });
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !isDesktopSidebar()) closeSidebar();
            });

            initializeErproDatatables(document);

            if (window.jQuery && jQuery.fn.DataTable) {
                window.addEventListener('resize', function () {
                    jQuery.fn.dataTable.tables({ visible: true, api: true }).columns.adjust().responsive.recalc();
                });
            }
            bindSweetAlertConfirmations(document);
            showErproFlashNotifications();

            document.querySelectorAll('.modal').forEach(function (modalElement) {
                modalElement.addEventListener('shown.bs.modal', function () {
                    initializeErproSelect2(modalElement);
                    bindSweetAlertConfirmations(modalElement);
                });

                modalElement.addEventListener('hidden.bs.modal', function () {
                    setTimeout(cleanupOrphanedModalBackdrops, 50);
                });
            });

            document.addEventListener('click', function (event) {
                if (event.target && event.target.matches('[data-bs-dismiss="modal"]')) {
                    setTimeout(cleanupOrphanedModalBackdrops, 50);
                }
            });

            observeBackdropLeaks();
            cleanupOrphanedModalBackdrops();
            initializeTutorialGuide();
        });
    </script>
    @stack('scripts')
</body>
</html>
