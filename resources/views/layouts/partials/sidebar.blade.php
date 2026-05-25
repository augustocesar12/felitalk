@php
    $user = auth()->user();
    $canManageCatalogs = $user?->isAdmin() || $user?->isManager();
    $canManageCompany = $user?->canManageCompanySettings() ?? false;
    $canManageInstances = $user?->canManageWhatsappInstances() ?? false;
    $canAccessAttachments = $user?->canAccessAttachmentPortal() ?? false;
    $canAccessTickets = $user?->canAccessTicketModule() ?? false;
    $canAccessReports = $user?->isAdmin() || $user?->isManager();
    $canAccessServerMetrics = $user?->isAdmin() ?? false;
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
        'reports.index'
    );
    $catalogsActive = request()->is('settings/departments*') || request()->is('settings/attendants*') || request()->is('settings/students*') || request()->is('settings/contacts*') || request()->is('settings/staff-members*');
    $settingsActive = request()->is('settings/organization*') || request()->is('settings/whatsapp-instances*') || request()->is('settings/message-templates*') || request()->is('settings/privacy-requests*') || request()->routeIs('admin.server-metrics.*');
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
                    <a href="{{ route('tickets.index') }}" class="sidebar-link {{ request()->routeIs('tickets.index') ? 'active' : '' }}">
                        <i class="bi bi-ticket-perforated"></i><span>Chamados</span>
                    </a>
                @endif
                @if($canAccessReports)
                    <a href="{{ route('reports.index') }}" class="sidebar-link {{ request()->routeIs('reports.index') ? 'active' : '' }}">
                        <i class="bi bi-bar-chart"></i><span>Relatórios e SLA</span>
                    </a>
                @endif
            </div>
        </details>

        @if($canManageCatalogs)
            <details class="sidebar-group" @if($catalogsActive) open @endif>
                <summary class="sidebar-group-summary">
                    <span class="nav-section-label">Cadastros</span>
                    <i class="bi bi-chevron-down sidebar-group-icon"></i>
                </summary>
                <div class="sidebar-group-links">
                    <a href="{{ route('settings.departments.index') }}" class="sidebar-link {{ request()->is('settings/departments*') ? 'active' : '' }}">
                        <i class="bi bi-diagram-3"></i><span>Departamentos</span>
                    </a>
                    <a href="{{ route('settings.students.index') }}" class="sidebar-link {{ request()->is('settings/students*') ? 'active' : '' }}">
                        <i class="bi bi-mortarboard"></i><span>Alunos</span>
                    </a>
                    <a href="{{ route('settings.contacts.index') }}" class="sidebar-link {{ request()->is('settings/contacts*') ? 'active' : '' }}">
                        <i class="bi bi-person-lines-fill"></i><span>Contatos</span>
                    </a>
                    <a href="{{ route('settings.staff-members.index') }}" class="sidebar-link {{ request()->is('settings/staff-members*') ? 'active' : '' }}">
                        <i class="bi bi-person-badge"></i><span>Pessoas internas</span>
                    </a>
                    <a href="{{ route('settings.attendants.index') }}" class="sidebar-link {{ request()->is('settings/attendants*') ? 'active' : '' }}">
                        <i class="bi bi-people"></i><span>Atendentes</span>
                    </a>
                </div>
            </details>
        @endif

        @if($canManageCompany || $canManageInstances)
            <details class="sidebar-group" @if($settingsActive) open @endif>
                <summary class="sidebar-group-summary">
                    <span class="nav-section-label">Configurações</span>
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
                            <i class="bi bi-phone"></i><span>Instâncias WhatsApp</span>
                        </a>
                        <a href="{{ route('settings.message-templates.index') }}" class="sidebar-link {{ request()->is('settings/message-templates*') ? 'active' : '' }}">
                            <i class="bi bi-chat-square-text"></i><span>Templates</span>
                        </a>
                    @endif
                    @if($canManageCompany)
                        <a href="{{ route('settings.privacy-requests.index') }}" class="sidebar-link {{ request()->is('settings/privacy-requests*') ? 'active' : '' }}">
                            <i class="bi bi-shield-check"></i><span>Solicitações LGPD</span>
                        </a>
                    @endif
                    @if($canAccessServerMetrics)
                        <a href="{{ route('admin.server-metrics.index') }}" class="sidebar-link {{ request()->routeIs('admin.server-metrics.*') ? 'active' : '' }}">
                            <i class="bi bi-speedometer2"></i><span>Métrica do servidor</span>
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
