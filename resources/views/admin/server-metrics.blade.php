@extends('layouts.painel')
@section('title', 'Metricas do servidor')

@section('content')
<div class="page-header">
    <div>
        <h1>Metricas do servidor</h1>
        <p>Painel tecnico em tempo real para administradores acompanharem uso de recursos antes e depois da publicacao.</p>
    </div>
    <button type="button" class="btn-outline-erpro" id="refresh-server-metrics">
        <i class="bi bi-arrow-clockwise"></i> Atualizar agora
    </button>
</div>

<div class="server-metrics-grid">
    <div class="server-metric-card server-metric-card-accent">
        <div class="server-metric-top">
            <span>Processamento</span>
            <i class="bi bi-cpu"></i>
        </div>
        <strong><span id="metric-cpu-percent">{{ $snapshot['server']['cpu_percent'] ?? '-' }}</span><em>%</em></strong>
        <small>CPU do servidor</small>
        <div class="server-metric-bar"><i id="metric-cpu-bar" style="width:{{ $snapshot['server']['cpu_percent'] ?? 0 }}%;"></i></div>
    </div>
    <div class="server-metric-card server-metric-card-green">
        <div class="server-metric-top">
            <span>Memoria RAM</span>
            <i class="bi bi-memory"></i>
        </div>
        <strong><span id="metric-server-memory-percent">{{ $snapshot['server']['memory_percent'] ?? '-' }}</span><em>%</em></strong>
        <small><span id="metric-server-memory-used">{{ $snapshot['server']['memory_used_gb'] ?? '-' }}</span> GB usados de <span id="metric-server-memory-total">{{ $snapshot['server']['memory_total_gb'] ?? '-' }}</span> GB</small>
        <div class="server-metric-bar"><i id="metric-server-memory-bar" style="width:{{ $snapshot['server']['memory_percent'] ?? 0 }}%;"></i></div>
    </div>
    <div class="server-metric-card">
        <div class="server-metric-top">
            <span>Banco de dados</span>
            <i class="bi bi-database-check"></i>
        </div>
        <strong id="metric-db-status">{{ $snapshot['database']['ok'] ? 'Online' : 'Falha' }}</strong>
        <small><span id="metric-db-latency">{{ $snapshot['database']['latency_ms'] }}</span> ms de latencia local</small>
    </div>
    <div class="server-metric-card">
        <div class="server-metric-top">
            <span>Memoria PHP</span>
            <i class="bi bi-braces"></i>
        </div>
        <strong><span id="metric-memory-used">{{ $snapshot['php']['memory_used_mb'] }}</span><em>MB</em></strong>
        <small>Pico: <span id="metric-memory-peak">{{ $snapshot['php']['memory_peak_mb'] }}</span> MB</small>
    </div>
    <div class="server-metric-card">
        <div class="server-metric-top">
            <span>Armazenamento</span>
            <i class="bi bi-device-hdd"></i>
        </div>
        <strong><span id="metric-disk-percent">{{ $snapshot['disk']['used_percent'] ?? '-' }}</span><em>%</em></strong>
        <small><span id="metric-disk-used">{{ $snapshot['disk']['used_gb'] }}</span> GB usados de <span id="metric-disk-total">{{ $snapshot['disk']['total_gb'] }}</span> GB</small>
        <div class="server-metric-bar"><i id="metric-disk-bar" style="width:{{ $snapshot['disk']['used_percent'] ?? 0 }}%;"></i></div>
    </div>
    <div class="server-metric-card">
        <div class="server-metric-top">
            <span>Ambiente</span>
            <i class="bi bi-shield-check"></i>
        </div>
        <strong id="metric-environment">{{ $snapshot['server']['environment'] }}</strong>
        <small>Debug: <span id="metric-debug">{{ $snapshot['server']['debug'] ? 'ligado' : 'desligado' }}</span></small>
    </div>
</div>

<div class="server-metrics-layout">
    <div class="erpro-card">
        <div class="reports-section-heading">
            <div>
                <h2>Historico dos ultimos minutos</h2>
                <p>Atualiza automaticamente a cada 5 segundos enquanto a pagina estiver aberta.</p>
            </div>
            <span class="reports-pill">Ultima leitura: <span id="metric-captured-at">{{ $snapshot['captured_at'] }}</span></span>
        </div>
        <div class="server-chart-wrap">
            <canvas id="serverMetricsChart" height="120"></canvas>
        </div>
    </div>

    <div class="erpro-card">
        <div class="reports-section-heading">
            <div>
                <h2>Diagnostico rapido</h2>
                <p>Indicadores uteis para validar producao.</p>
            </div>
        </div>
        <div class="server-diagnostic-list">
            <div>
                <span>Sistema operacional</span>
                <strong id="metric-os">{{ $snapshot['server']['os'] }}</strong>
            </div>
            <div>
                <span>PHP / Laravel</span>
                <strong id="metric-stack">PHP {{ $snapshot['php']['version'] }} / Laravel {{ $snapshot['server']['laravel_version'] }}</strong>
            </div>
            <div>
                <span>Fila / cache</span>
                <strong id="metric-drivers">{{ $snapshot['server']['queue_connection'] }} / {{ $snapshot['server']['cache_store'] }}</strong>
            </div>
            <div>
                <span>Carga do servidor</span>
                <strong id="metric-load">
                    {{ $snapshot['server']['load_average'] ? implode(' / ', $snapshot['server']['load_average']) : 'Nao disponivel no Windows' }}
                </strong>
            </div>
            <div>
                <span>Disco monitorado</span>
                <strong id="metric-disk-path">{{ $snapshot['disk']['path'] }}</strong>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const endpoint = @json(route('admin.server-metrics.snapshot'));
        const labels = [];
        const phpMemorySeries = [];
        const serverMemorySeries = [];
        const cpuSeries = [];
        const diskSeries = [];
        const dbSeries = [];
        const maxPoints = 24;
        const canvas = document.getElementById('serverMetricsChart');

        const chart = new Chart(canvas, {
            type: 'line',
            data: {
                labels,
                datasets: [
                    {
                        label: 'Memoria PHP (%)',
                        data: phpMemorySeries,
                        borderColor: '#2563eb',
                        backgroundColor: 'rgba(37, 99, 235, .12)',
                        tension: .35,
                        fill: true,
                    },
                    {
                        label: 'CPU servidor (%)',
                        data: cpuSeries,
                        borderColor: '#dc2626',
                        backgroundColor: 'rgba(220, 38, 38, .10)',
                        tension: .35,
                    },
                    {
                        label: 'RAM servidor (%)',
                        data: serverMemorySeries,
                        borderColor: '#059669',
                        backgroundColor: 'rgba(5, 150, 105, .10)',
                        tension: .35,
                    },
                    {
                        label: 'Disco usado (%)',
                        data: diskSeries,
                        borderColor: '#d97706',
                        backgroundColor: 'rgba(217, 119, 6, .10)',
                        tension: .35,
                    },
                    {
                        label: 'DB latencia (ms)',
                        data: dbSeries,
                        borderColor: '#16a34a',
                        backgroundColor: 'rgba(22, 163, 74, .10)',
                        tension: .35,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    y: { beginAtZero: true },
                },
                plugins: {
                    legend: { position: 'bottom' },
                },
            },
        });

        function setText(id, value) {
            const element = document.getElementById(id);
            if (element) element.textContent = value ?? '-';
        }

        function setBar(id, value) {
            const element = document.getElementById(id);
            if (element) element.style.width = `${Math.max(0, Math.min(100, Number(value || 0)))}%`;
        }

        function pushPoint(snapshot) {
            labels.push(snapshot.captured_at.split(' ').pop());
            phpMemorySeries.push(snapshot.php.memory_percent ?? 0);
            cpuSeries.push(snapshot.server.cpu_percent ?? 0);
            serverMemorySeries.push(snapshot.server.memory_percent ?? 0);
            diskSeries.push(snapshot.disk.used_percent ?? 0);
            dbSeries.push(snapshot.database.latency_ms ?? 0);

            while (labels.length > maxPoints) {
                labels.shift();
                phpMemorySeries.shift();
                cpuSeries.shift();
                serverMemorySeries.shift();
                diskSeries.shift();
                dbSeries.shift();
            }

            chart.update('none');
        }

        function applySnapshot(snapshot) {
            setText('metric-cpu-percent', snapshot.server.cpu_percent);
            setText('metric-server-memory-percent', snapshot.server.memory_percent);
            setText('metric-server-memory-used', snapshot.server.memory_used_gb);
            setText('metric-server-memory-total', snapshot.server.memory_total_gb);
            setText('metric-db-status', snapshot.database.ok ? 'Online' : 'Falha');
            setText('metric-db-latency', snapshot.database.latency_ms);
            setText('metric-memory-used', snapshot.php.memory_used_mb);
            setText('metric-memory-peak', snapshot.php.memory_peak_mb);
            setText('metric-disk-percent', snapshot.disk.used_percent ?? '-');
            setText('metric-disk-used', snapshot.disk.used_gb);
            setText('metric-disk-total', snapshot.disk.total_gb);
            setText('metric-environment', snapshot.server.environment);
            setText('metric-debug', snapshot.server.debug ? 'ligado' : 'desligado');
            setText('metric-captured-at', snapshot.captured_at);
            setText('metric-os', snapshot.server.os);
            setText('metric-stack', `PHP ${snapshot.php.version} / Laravel ${snapshot.server.laravel_version}`);
            setText('metric-drivers', `${snapshot.server.queue_connection} / ${snapshot.server.cache_store}`);
            setText('metric-load', snapshot.server.load_average ? snapshot.server.load_average.join(' / ') : 'Nao disponivel no Windows');
            setText('metric-disk-path', snapshot.disk.path);
            setBar('metric-cpu-bar', snapshot.server.cpu_percent);
            setBar('metric-server-memory-bar', snapshot.server.memory_percent);
            setBar('metric-disk-bar', snapshot.disk.used_percent);
            pushPoint(snapshot);
        }

        async function refreshMetrics() {
            try {
                const response = await fetch(endpoint, {
                    headers: { 'Accept': 'application/json' },
                });

                if (!response.ok) return;

                applySnapshot(await response.json());
            } catch (error) {
                console.warn('Falha ao atualizar metricas do servidor.', error);
            }
        }

        applySnapshot(@json($snapshot));
        document.getElementById('refresh-server-metrics')?.addEventListener('click', refreshMetrics);
        setInterval(refreshMetrics, 5000);
    });
</script>
@endpush
