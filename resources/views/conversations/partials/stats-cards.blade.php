<div class="row g-3 mb-4">
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#fef3c7;color:#d97706;"><i class="bi bi-hourglass-split"></i></div>
            <div class="stat-label">Aguardando</div>
            <div class="stat-value">{{ $stats['waiting'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#dbeafe;color:#1d4ed8;"><i class="bi bi-chat-dots"></i></div>
            <div class="stat-label">Abertas</div>
            <div class="stat-value">{{ $stats['open'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#fee2e2;color:#dc2626;"><i class="bi bi-envelope-exclamation"></i></div>
            <div class="stat-label">Nao lidas</div>
            <div class="stat-value">{{ $stats['unread'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#d1fae5;color:#059669;"><i class="bi bi-person-check"></i></div>
            <div class="stat-label">Meus atendimentos</div>
            <div class="stat-value">{{ $stats['mine'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#ede9fe;color:#7c3aed;"><i class="bi bi-building"></i></div>
            <div class="stat-label">Interno portal</div>
            <div class="stat-value">{{ $stats['internal'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#fef3c7;color:#b45309;"><i class="bi bi-life-preserver"></i></div>
            <div class="stat-label">Tickets</div>
            <div class="stat-value">{{ $stats['tickets'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#fee2e2;color:#dc2626;"><i class="bi bi-person-dash"></i></div>
            <div class="stat-label">Sem responsavel</div>
            <div class="stat-value">{{ $stats['unassigned'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="stat-card">
            <div class="stat-icon" style="background:#ffedd5;color:#ea580c;"><i class="bi bi-clock-history"></i></div>
            <div class="stat-label">Fora do horario</div>
            <div class="stat-value">{{ $stats['outside_hours'] }}</div>
        </div>
    </div>
</div>
