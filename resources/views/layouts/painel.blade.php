<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Portal Escolar - @yield('title', 'Painel')</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="{{ asset('css/painel.css') }}" rel="stylesheet">
    @stack('styles')
</head>
<body>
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
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ asset('js/datatable-ptbr.js') }}"></script>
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
            syncSidebarToggleState();
        }

        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('open');
            document.getElementById('sidebar-overlay').classList.remove('active');
            syncSidebarToggleState();
        }

        function applySidebarPreference() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebar-overlay');
            const hidden = localStorage.getItem('erpro.sidebarHidden') === '1';

            if (isDesktopSidebar()) {
                document.body.classList.toggle('sidebar-hidden', hidden);
                sidebar.classList.remove('open');
                overlay.classList.remove('active');
            } else {
                document.body.classList.remove('sidebar-hidden');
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
                    const isEssential = compactMobile
                        ? (isFirst || isLast)
                        : (isFirst || isLast || essentialPatterns.some((pattern) => pattern.test(label)));

                    header.classList.add(isEssential ? 'all' : 'desktop');
                });
            }

            jQuery(scope).find('.js-erpro-datatable').each(function () {
                if (! jQuery.fn.DataTable.isDataTable(this)) {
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

                    jQuery(this).DataTable({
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
                        columnDefs: [
                            { orderable: false, targets: 'no-sort' }
                        ]
                    });
                }
            });

            initializeErproSelect2(scope);
        }

        window.initializeErproDatatables = initializeErproDatatables;

        document.addEventListener('DOMContentLoaded', function () {
            applySidebarPreference();
            window.addEventListener('resize', applySidebarPreference);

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
        });
    </script>
    @stack('scripts')
</body>
</html>
