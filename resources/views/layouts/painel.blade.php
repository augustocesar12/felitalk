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
    <script src="{{ asset('js/datatable-ptbr.js') }}"></script>
    <script>
        window.erproLabels = {
            conversationStatuses: @json(\App\Models\Conversation::statusOptions()),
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

        function toggleSidebar() {
            document.getElementById('sidebar').classList.toggle('open');
            document.getElementById('sidebar-overlay').classList.toggle('active');
        }
        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('open');
            document.getElementById('sidebar-overlay').classList.remove('active');
        }
        document.addEventListener('DOMContentLoaded', function () {
            if (window.jQuery && jQuery.fn.DataTable) {
                jQuery('.js-erpro-datatable').each(function () {
                    if (! jQuery.fn.DataTable.isDataTable(this)) {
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
                            responsive: true,
                            language: window.DataTablePtBR || {},
                            order: [],
                            columnDefs: [
                                { orderable: false, targets: 'no-sort' }
                            ]
                        });
                    }
                });
            }

            initializeErproSelect2(document);

            document.querySelectorAll('.modal').forEach(function (modalElement) {
                modalElement.addEventListener('shown.bs.modal', function () {
                    initializeErproSelect2(modalElement);
                });
            });
        });
    </script>
    @stack('scripts')
</body>
</html>
