@php
    $user = auth()->user();
    $canManageDepartmentVariables = $user?->canManageDepartmentVariables() ?? false;
    $canManageStudents = $user?->canManageStudents() ?? false;
    $canManageContacts = $user?->canManageContacts() ?? false;
    $canManageStaffMembers = $user?->canManageStaffMembers() ?? false;
    $canManageAttendants = $user?->canManageAttendants() ?? false;
    $canManageCompany = $user?->canManageCompanySettings() ?? false;
    $canManageInstances = $user?->canManageWhatsappInstances() ?? false;
    $canManageTemplates = $user?->canManageMessageTemplates() ?? false;
    $canAccessAttachments = $user?->canAccessAttachmentPortal() ?? false;
    $canAccessTickets = $user?->canAccessTicketModule() ?? false;
    $canAccessReports = $user?->canAccessReports() ?? false;
    $canAccessServerMetrics = $user?->isAdmin() ?? false;
    $canAccessEventSales = ($user?->canManageEventSales() ?? false)
        && \App\Models\Department::query()->where('organization_id', $user?->organization_id)->where('event_table_sales_enabled', true)->exists();
    $canAccessContextSearch = ($user?->isAdmin() ?? false)
        && \Illuminate\Support\Facades\Route::has('admin.conversation-context-search.index');
    $accountActive = request()->routeIs('profile.*', 'help.index', 'help.reports-roadmap', 'help.production-readiness');

    $attendanceActive = request()->routeIs(
        'conversations.index',
        'conversations.refresh',
        'conversations.show',
        'conversations.messages.*',
        'conversations.assign',
        'conversations.transfer-*',
        'conversations.close',
        'conversations.reopen',
        'conversations.attachments.*',
        'tickets.index',
        'tickets.show',
        'tickets.status',
        'tickets.inventory-consumption',
        'inventory.index',
        'inventory.store',
        'inventory.update',
        'reports.index',
        'admin.conversation-context-search.*'
    );
    $catalogsActive = request()->is('settings/students*')
        || request()->is('settings/contacts*')
        || request()->is('settings/staff-members*')
        || request()->is('settings/attendants*')
        || request()->is('settings/departments*');
    $settingsActive = request()->is('settings/organization*')
        || request()->is('settings/whatsapp-instances*')
        || request()->is('settings/message-templates*')
        || request()->is('settings/privacy-requests*')
        || request()->routeIs('admin.server-metrics.*');
@endphp

<aside id="sidebar">
    <a href="{{ route('conversations.index') }}" class="sidebar-logo">
        <div class="sidebar-logo-icon">E</div>
        <div class="sidebar-logo-text">Portal<span>Escolar</span></div>
    </a>

    <nav class="sidebar-nav">
        <details class="sidebar-group" @if($attendanceActive) open @endif>
            <summary class="sidebar-group-summary">
                <span class="nav-section-label">Atendimento</span>
                <i class="bi bi-chevron-down sidebar-group-icon"></i>
            </summary>
            <div class="sidebar-group-links">
                <a href="{{ route('conversations.index') }}" class="sidebar-link {{ request()->routeIs('conversations.index', 'conversations.refresh', 'conversations.show', 'conversations.messages.*', 'conversations.assign', 'conversations.transfer-*', 'conversations.close', 'conversations.reopen') ? 'active' : '' }}">
                    <i class="bi bi-whatsapp"></i><span>Central WhatsApp</span>
                </a>
                @if($canAccessAttachments)
                    <a href="{{ route('conversations.attachments.index') }}" class="sidebar-link {{ request()->routeIs('conversations.attachments.*') ? 'active' : '' }}">
                        <i class="bi bi-paperclip"></i><span>Anexos</span>
                    </a>
                @endif
                @if($canAccessTickets)
                    <a href="{{ route('tickets.index') }}" class="sidebar-link {{ request()->routeIs('tickets.index', 'tickets.show', 'tickets.status', 'tickets.inventory-consumption') ? 'active' : '' }}">
                        <i class="bi bi-ticket-perforated"></i><span>Chamados</span>
                    </a>
                    <a href="{{ route('inventory.index') }}" class="sidebar-link {{ request()->routeIs('inventory.index', 'inventory.store', 'inventory.update') ? 'active' : '' }}">
                        <i class="bi bi-box-seam"></i><span>Inventario</span>
                    </a>
                @endif
                 @if($canAccessReports)
                    <a href="{{ route('reports.index') }}" class="sidebar-link {{ request()->routeIs('reports.index') ? 'active' : '' }}">
                        <i class="bi bi-bar-chart"></i><span>Relatorios e SLA</span>
                    </a>
                 @endif
                @if($canAccessEventSales)
                    <a href="{{ route('events.index') }}" class="sidebar-link {{ request()->routeIs('events.*') ? 'active' : '' }}">
                        <i class="bi bi-grid-3x3-gap"></i><span>Eventos e mesas</span>
                    </a>
                @endif
                @if($canAccessContextSearch)
                    <a href="{{ route('admin.conversation-context-search.index') }}" class="sidebar-link {{ request()->routeIs('admin.conversation-context-search.*') ? 'active' : '' }}">
                        <i class="bi bi-search"></i><span>Busca por contexto</span>
                    </a>
                @endif
            </div>
        </details>

        @if($canManageStudents || $canManageContacts || $canManageStaffMembers || $canManageAttendants || $canManageDepartmentVariables)
            <details class="sidebar-group" @if($catalogsActive) open @endif>
                <summary class="sidebar-group-summary">
                    <span class="nav-section-label">Cadastros</span>
                    <i class="bi bi-chevron-down sidebar-group-icon"></i>
                </summary>
                <div class="sidebar-group-links">
                    @if($canManageStudents)
                        <a href="{{ route('settings.students.index') }}" class="sidebar-link {{ request()->is('settings/students*') ? 'active' : '' }}">
                            <i class="bi bi-mortarboard"></i><span>Alunos</span>
                        </a>
                    @endif
                    @if($canManageContacts)
                        <a href="{{ route('settings.contacts.index') }}" class="sidebar-link {{ request()->is('settings/contacts*') ? 'active' : '' }}">
                            <i class="bi bi-person-lines-fill"></i><span>Contatos</span>
                        </a>
                    @endif
                    @if($canManageStaffMembers)
                        <a href="{{ route('settings.staff-members.index') }}" class="sidebar-link {{ request()->is('settings/staff-members*') ? 'active' : '' }}">
                            <i class="bi bi-person-badge"></i><span>Pessoas internas</span>
                        </a>
                    @endif
                    @if($canManageAttendants)
                        <a href="{{ route('settings.attendants.index') }}" class="sidebar-link {{ request()->is('settings/attendants*') ? 'active' : '' }}">
                            <i class="bi bi-people"></i><span>Atendentes</span>
                        </a>
                    @endif
                    @if($canManageDepartmentVariables)
                        <a href="{{ route('settings.departments.index') }}" class="sidebar-link {{ request()->is('settings/departments*') ? 'active' : '' }}">
                            <i class="bi bi-diagram-3"></i><span>Departamento</span>
                        </a>
                    @endif
                </div>
            </details>
        @endif

        @if($canManageDepartmentVariables || $canManageCompany || $canManageInstances || $canManageTemplates)
            <details class="sidebar-group" @if($settingsActive) open @endif>
                <summary class="sidebar-group-summary">
                    <span class="nav-section-label">Configuracoes</span>
                    <i class="bi bi-chevron-down sidebar-group-icon"></i>
                </summary>
                <div class="sidebar-group-links">
                    @if($canManageCompany)
                        <a href="{{ route('settings.organization.edit') }}" class="sidebar-link {{ request()->is('settings/organization*') ? 'active' : '' }}">
                            <i class="bi bi-building-gear"></i><span>Empresa</span>
                        </a>
                    @endif
                    @if($canManageInstances)
                        <a href="{{ route('settings.whatsapp-instances.index') }}" class="sidebar-link {{ request()->is('settings/whatsapp-instances*') ? 'active' : '' }}">
                            <i class="bi bi-phone"></i><span>Instancias WhatsApp</span>
                        </a>
                    @endif
                    @if($canManageTemplates)
                        <a href="{{ route('settings.message-templates.index') }}" class="sidebar-link {{ request()->is('settings/message-templates*') ? 'active' : '' }}">
                            <i class="bi bi-chat-square-text"></i><span>Templates</span>
                        </a>
                    @endif
                    @if($canManageCompany)
                        <a href="{{ route('settings.privacy-requests.index') }}" class="sidebar-link {{ request()->is('settings/privacy-requests*') ? 'active' : '' }}">
                            <i class="bi bi-shield-check"></i><span>Solicitacoes LGPD</span>
                        </a>
                    @endif
                    @if($canAccessServerMetrics)
                        <a href="{{ route('admin.server-metrics.index') }}" class="sidebar-link {{ request()->routeIs('admin.server-metrics.*') ? 'active' : '' }}">
                            <i class="bi bi-speedometer2"></i><span>Metrica do servidor</span>
                        </a>
                    @endif
                </div>
            </details>
        @endif

        <details class="sidebar-group" @if($accountActive) open @endif>
            <summary class="sidebar-group-summary">
                <span class="nav-section-label">Conta e Ajuda</span>
                <i class="bi bi-chevron-down sidebar-group-icon"></i>
            </summary>
            <div class="sidebar-group-links">
                <a href="{{ route('profile.edit') }}" class="sidebar-link {{ request()->routeIs('profile.*') ? 'active' : '' }}">
                    <i class="bi bi-person-gear"></i><span>Meu perfil</span>
                </a>
                <a href="{{ route('help.index') }}" class="sidebar-link {{ request()->routeIs('help.index') ? 'active' : '' }}">
                    <i class="bi bi-life-preserver"></i><span>Ajuda</span>
                </a>
            </div>
        </details>
    </nav>

    <div class="sidebar-footer">
        <div class="sidebar-user">
            <div class="user-avatar">{{ strtoupper(substr(auth()->user()->name ?? 'P', 0, 1)) }}</div>
            <div class="user-info">
                <div class="user-name">{{ auth()->user()->name ?? 'Portal Escolar' }}</div>
                <div class="user-role">{{ auth()->user() ? \App\Models\User::roleLabel(auth()->user()->role) : 'modo inicial' }}</div>
            </div>
        </div>
        @auth
            <form method="POST" action="{{ route('logout') }}" style="margin-top:10px;">
                @csrf
                <button type="submit" class="btn-outline-erpro" style="width:100%;justify-content:center;color:#e5e7eb;border-color:rgba(255,255,255,.12);">
                    <i class="bi bi-box-arrow-right"></i> Sair
                </button>
            </form>
        @endauth
    </div>
</aside>
