@php
    $user = auth()->user();
    $organization = $user?->organization;
    $customerBillingCount = $user?->isAdmin() && $organization
        ? app(\App\Services\CustomerBillingSnapshotService::class)->pendingCountFor($organization)
        : 0;
    $customerBillingLabel = $customerBillingCount > 0
        ? 'Área do Cliente: '.$customerBillingCount.' '.($customerBillingCount === 1 ? 'cobrança em aberto' : 'cobranças em aberto')
        : 'Área do Cliente';
    $canManageDepartmentVariables = $user?->canManageDepartmentVariables() ?? false;
    $canManageStudents = ($user?->canManageStudents() ?? false) && $organization
        && app(\App\Services\Features\FeatureManager::class)->enabled($organization, 'school');
    $canManageContacts = $user?->canManageContacts() ?? false;
    $canAccessCustomerCompanies = $user?->canCreateCustomerCompanies() ?? false;
    $canManageStaffMembers = $user?->canManageStaffMembers() ?? false;
    $canManageAttendants = $user?->canManageAttendants() ?? false;
    $canManageCompany = $user?->canManageCompanySettings() ?? false;
    $canManageInstances = $user?->canManageWhatsappInstances() ?? false;
    $canManageTemplates = $user?->canManageMessageTemplates() ?? false;
    $canAccessAttachments = ($user?->hasFeature('attachments') ?? false) && ($user?->canAccessAttachmentPortal() ?? false);
    $canAccessTickets = ($user?->hasFeature('tickets') ?? false) && ($user?->canAccessTicketModule() ?? false);
    $canAccessInventory = ($user?->hasFeature('inventory') ?? false) && $canAccessTickets;
    $canAccessReports = ($user?->hasFeature('reports_basic') ?? false) && ($user?->canAccessReports() ?? false);
    $canAccessOpportunities = $user?->hasFeature('opportunities') ?? false;
    $canAccessContextSearch = ($user?->hasFeature('context_search') ?? false)
        && ($user?->isAdmin() ?? false)
        && \Illuminate\Support\Facades\Route::has('admin.conversation-context-search.index');
    $canAccessEventSales = ($user?->hasFeature('events') ?? false)
        && ($user?->canManageEventSales() ?? false)
        && \App\Models\Department::query()->where('organization_id', $user?->organization_id)->where('event_table_sales_enabled', true)->exists();
    $canAccessManualEventSales = ($user?->hasFeature('events') ?? false)
        && ($user?->canAccessManualEventSales() ?? false)
        && \App\Models\Department::query()->where('organization_id', $user?->organization_id)->where('event_table_sales_enabled', true)->exists();
    $settingsActive = request()->routeIs('settings.organization.*', 'settings.departments.*', 'settings.students.*', 'settings.staff-members.*', 'settings.privacy-requests.*');
    $hasSettingsLinks = $canManageCompany || $canManageDepartmentVariables || $canManageStudents || $canManageStaffMembers;
@endphp

<aside id="sidebar">
    <a href="{{ route('conversations.index') }}" class="sidebar-logo" title="FeliTalk">
        <div class="sidebar-logo-icon">F</div>
        <div class="sidebar-logo-text">Feli<span>Talk</span></div>
    </a>

    <nav class="sidebar-nav" aria-label="Navegacao principal">
        <div class="nav-section-label">Trabalho</div>
        @if($user?->isAdmin() && $organization && app(\App\Services\Assistant\AssistantAccess::class)->entitled($organization))
            <a href="{{ route('assistant.index') }}" class="sidebar-link {{ request()->routeIs('assistant.*') ? 'active' : '' }}"><i class="bi bi-robot"></i><span>Assistente</span></a>
        @endif
        @if($user?->isAdmin() && $user->hasFeature('attendance'))
            <a href="{{ route('dashboard') }}" class="sidebar-link {{ request()->routeIs('dashboard') ? 'active' : '' }}"><i class="bi bi-grid"></i><span>Dashboard</span></a>
        @endif
        @if($user?->isAdmin())
            <a href="{{ route('customer-area.index') }}" class="sidebar-link sidebar-customer-area-link {{ request()->routeIs('customer-area.*') ? 'active' : '' }}" title="{{ $customerBillingLabel }}" aria-label="{{ $customerBillingLabel }}">
                <i class="bi bi-person-badge" aria-hidden="true"></i><span>Área do Cliente</span>
                @if($customerBillingCount > 0)
                    <span class="sidebar-customer-billing-badge" data-billing-count="{{ $customerBillingCount }}" aria-hidden="true">{{ $customerBillingCount > 99 ? '99+' : $customerBillingCount }}</span>
                @endif
            </a>
        @endif
        <a href="{{ route('conversations.index') }}" title="Atendimentos" class="sidebar-link {{ request()->routeIs('conversations.*') && ! request()->routeIs('conversations.attachments.*', 'conversations.deleted', 'conversations.restore') ? 'active' : '' }}">
            <i class="bi bi-chat-dots"></i><span>Atendimento</span>
        </a>
        @if($user && ! $user->isViewer() && ! request()->attributes->has('platform_view'))
            <a href="{{ route('conversations.deleted') }}" title="Atendimentos excluídos" aria-label="Atendimentos excluídos" class="sidebar-link {{ request()->routeIs('conversations.deleted') ? 'active' : '' }}">
                <i class="bi bi-trash3" aria-hidden="true"></i><span>Excluídos</span>
            </a>
        @endif
        @if($canAccessAttachments)
            <a href="{{ route('conversations.attachments.index') }}" title="Anexos dos meus departamentos" class="sidebar-link sidebar-attachments-link {{ request()->routeIs('conversations.attachments.*') ? 'active' : '' }}">
                <i class="bi bi-paperclip"></i><span>Anexos</span>
            </a>
        @endif
        @if($canAccessOpportunities)
            <a href="{{ route('opportunities.index') }}" title="Oportunidades" class="sidebar-link {{ request()->routeIs('opportunities.*') ? 'active' : '' }}">
                <i class="bi bi-kanban"></i><span>Oportunidades</span>
            </a>
        @endif
        @if($canManageContacts)
            <a href="{{ route('settings.contacts.index') }}" title="Contatos" class="sidebar-link {{ request()->is('settings/contacts*') ? 'active' : '' }}">
                <i class="bi bi-person-lines-fill"></i><span>Contatos</span>
            </a>
        @endif
        @if($canAccessCustomerCompanies)
            <a href="{{ route('customer-companies.index') }}" title="Empresas clientes" class="sidebar-link {{ request()->routeIs('customer-companies.*') ? 'active' : '' }}">
                <i class="bi bi-buildings"></i><span>Empresas clientes</span>
            </a>
        @endif

        @if($canAccessReports || $canAccessContextSearch)
            <div class="nav-section-label">Gestao</div>
            @if($canAccessReports)
                <a href="{{ route('reports.index') }}" title="Visao gerencial" class="sidebar-link {{ request()->routeIs('reports.*') ? 'active' : '' }}">
                    <i class="bi bi-bar-chart"></i><span>Relatórios</span>
                </a>
            @endif
            @if($canAccessContextSearch)
                <a href="{{ route('admin.conversation-context-search.index') }}" title="Busca inteligente" class="sidebar-link {{ request()->routeIs('admin.conversation-context-search.*') ? 'active' : '' }}">
                    <i class="bi bi-stars"></i><span>Busca inteligente</span>
                </a>
            @endif
        @endif

        @if($user?->isAdmin() && $organization && app(\App\Services\Features\EntitlementService::class)->allows($organization, 'digital_sales'))
            <div class="nav-section-label">Vendas</div>
            <a href="{{ route('digital-sales.index') }}" class="sidebar-link {{ request()->routeIs('digital-sales.*') ? 'active' : '' }}">
                <i class="bi bi-file-earmark-pdf"></i><span>Vendas digitais</span>
            </a>
        @endif

        @if($canAccessTickets || $canAccessInventory || $canAccessEventSales || $canAccessManualEventSales)
            <div class="nav-section-label">Aplicativos</div>
            @if($canAccessTickets)
                <a href="{{ route('tickets.index') }}" title="Chamados" class="sidebar-link {{ request()->routeIs('tickets.*') ? 'active' : '' }}">
                    <i class="bi bi-ticket-perforated"></i><span>Chamados</span>
                </a>
            @endif
            @if($canAccessInventory)
                <a href="{{ route('inventory.index') }}" title="Inventario" class="sidebar-link {{ request()->routeIs('inventory.*') ? 'active' : '' }}">
                    <i class="bi bi-box-seam"></i><span>Inventário</span>
                </a>
            @endif
            @if($canAccessEventSales)
                <a href="{{ route('events.index') }}" title="Eventos" class="sidebar-link {{ request()->routeIs('events.*') && ! request()->routeIs('events.sales.*') ? 'active' : '' }}">
                    <i class="bi bi-grid-3x3-gap"></i><span>Eventos</span>
                </a>
            @endif
            @if($canAccessManualEventSales)
                <a href="{{ route('events.sales.index') }}" title="Venda manual de mesas" class="sidebar-link {{ request()->routeIs('events.sales.*') ? 'active' : '' }}">
                    <i class="bi bi-cash-coin"></i><span>Vendas de mesas</span>
                </a>
            @endif
        @endif

        @if($canManageInstances || $canManageTemplates || $canManageAttendants || $hasSettingsLinks)
            <div class="nav-section-label">Administracao</div>
            @if($canManageInstances)
                <a href="{{ route('settings.whatsapp-instances.index') }}" class="sidebar-link {{ request()->routeIs('settings.whatsapp-instances.*') ? 'active' : '' }}"><i class="bi bi-plug"></i><span>Integrações</span></a>
            @endif
            @if($canManageAttendants)
                <a href="{{ route('settings.attendants.index') }}" class="sidebar-link {{ request()->routeIs('settings.attendants.*') ? 'active' : '' }}"><i class="bi bi-people"></i><span>Equipe</span></a>
            @endif
            @if($canManageTemplates)
                <a href="{{ route('settings.message-templates.index') }}" title="Automacoes e mensagens" class="sidebar-link {{ request()->is('settings/message-templates*') ? 'active' : '' }}">
                    <i class="bi bi-lightning-charge"></i><span>Automações</span>
                </a>
            @endif
            @if($hasSettingsLinks)
            <a href="{{ $canManageCompany ? route('settings.organization.edit') : ($canManageDepartmentVariables ? route('settings.departments.index') : ($canManageStudents ? route('settings.students.index') : route('settings.staff-members.index'))) }}" class="sidebar-link sidebar-settings-shortcut {{ $settingsActive ? 'active' : '' }}" aria-label="Abrir configurações" title="Configurações"><i class="bi bi-gear"></i><span>Configurações</span></a>
            <details class="sidebar-group sidebar-settings-group" @if($settingsActive) open @endif>
                <summary class="sidebar-group-summary sidebar-link {{ $settingsActive ? 'active' : '' }}">
                    <i class="bi bi-gear"></i><span>Configurações</span><i class="bi bi-chevron-down sidebar-group-icon"></i>
                </summary>
                <div class="sidebar-group-links">
                    @if($canManageCompany)<a href="{{ route('settings.organization.edit') }}" class="sidebar-sublink {{ request()->routeIs('settings.organization.*') ? 'active' : '' }}">Organização e recursos</a>@endif
                    @if($canManageDepartmentVariables)<a href="{{ route('settings.departments.index') }}" class="sidebar-sublink {{ request()->routeIs('settings.departments.*') ? 'active' : '' }}">Canais e filas</a>@endif
                    @if($canManageStudents)<a href="{{ route('settings.students.index') }}" class="sidebar-sublink {{ request()->routeIs('settings.students.*') ? 'active' : '' }}">Alunos</a>@endif
                    @if($canManageStaffMembers)<a href="{{ route('settings.staff-members.index') }}" class="sidebar-sublink {{ request()->routeIs('settings.staff-members.*') ? 'active' : '' }}">Pessoas internas</a>@endif
                    @if($canManageCompany)<a href="{{ route('settings.privacy-requests.index') }}" class="sidebar-sublink {{ request()->routeIs('settings.privacy-requests.*') ? 'active' : '' }}">Privacidade e LGPD</a>@endif
                </div>
            </details>
            @endif
        @endif
    </nav>

    <div class="sidebar-footer">
        <a href="{{ route('profile.edit') }}" class="sidebar-user" title="Meu perfil">
            <div class="user-avatar">{{ strtoupper(substr($user?->name ?? 'A', 0, 1)) }}</div>
            <div class="user-info">
                <div class="user-name">{{ $user?->name ?? 'Administrador' }}</div>
                <div class="user-role">{{ $user?->systemRoleLabel() }}</div>
            </div>
        </a>
        @auth
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="sidebar-logout" title="Sair"><i class="bi bi-box-arrow-right"></i><span>Sair</span></button>
            </form>
        @endauth
    </div>
</aside>
