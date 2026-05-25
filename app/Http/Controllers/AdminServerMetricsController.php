<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminServerMetricsController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.server-metrics', [
            'snapshot' => $this->snapshot($request),
        ]);
    }

    public function snapshotJson(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->snapshot($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Request $request): array
    {
        $organizationId = (int) $request->user()->organization_id;
        $startedAt = microtime(true);
        $databaseOk = true;

        try {
            DB::select('select 1');
        } catch (\Throwable) {
            $databaseOk = false;
        }

        $databaseMs = (int) round((microtime(true) - $startedAt) * 1000);
        $rootPath = base_path();
        $diskTotal = @disk_total_space($rootPath) ?: 0;
        $diskFree = @disk_free_space($rootPath) ?: 0;
        $diskUsed = max(0, $diskTotal - $diskFree);
        $memoryLimit = $this->bytesFromPhpIni(ini_get('memory_limit'));
        $memoryUsed = memory_get_usage(true);
        $peakMemory = memory_get_peak_usage(true);
        $loadAverage = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $serverMemory = $this->serverMemorySnapshot();
        $cpuPercent = $this->cpuUsagePercent();

        return [
            'captured_at' => now()->format('d/m/Y H:i:s'),
            'database' => [
                'ok' => $databaseOk,
                'latency_ms' => $databaseMs,
            ],
            'php' => [
                'version' => PHP_VERSION,
                'memory_used_mb' => $this->bytesToMegabytes($memoryUsed),
                'memory_peak_mb' => $this->bytesToMegabytes($peakMemory),
                'memory_limit_mb' => $memoryLimit > 0 ? $this->bytesToMegabytes($memoryLimit) : null,
                'memory_percent' => $memoryLimit > 0 ? min(100, (int) round(($memoryUsed / $memoryLimit) * 100)) : null,
            ],
            'disk' => [
                'total_gb' => $this->bytesToGigabytes($diskTotal),
                'used_gb' => $this->bytesToGigabytes($diskUsed),
                'free_gb' => $this->bytesToGigabytes($diskFree),
                'used_percent' => $diskTotal > 0 ? min(100, (int) round(($diskUsed / $diskTotal) * 100)) : null,
                'path' => $rootPath,
            ],
            'server' => [
                'os' => PHP_OS_FAMILY . ' / ' . php_uname('s'),
                'cpu_percent' => $cpuPercent,
                'memory_total_gb' => $serverMemory['total_gb'],
                'memory_used_gb' => $serverMemory['used_gb'],
                'memory_free_gb' => $serverMemory['free_gb'],
                'memory_percent' => $serverMemory['used_percent'],
                'load_average' => is_array($loadAverage) ? array_slice($loadAverage, 0, 3) : null,
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'laravel_version' => app()->version(),
                'queue_connection' => config('queue.default'),
                'cache_store' => config('cache.default'),
            ],
            'presence' => $this->presenceSnapshot($organizationId),
        ];
    }

    /**
     * @return array{
     *     web_sessions_total:int,
     *     recently_active_total:int,
     *     attendants_web_sessions_total:int,
     *     attendants_recently_active_total:int,
     *     users:array<int, array{
     *         id:int,
     *         name:string,
     *         role:string,
     *         is_attendant:bool,
     *         last_activity_at:string,
     *         has_active_session:bool,
     *         is_recently_active:bool
     *     }>
     * }
     */
    private function presenceSnapshot(int $organizationId): array
    {
        $emptyPresence = [
            'web_sessions_total' => 0,
            'recently_active_total' => 0,
            'attendants_web_sessions_total' => 0,
            'attendants_recently_active_total' => 0,
            'users' => [],
        ];

        try {
            $sessionTable = (string) config('session.table', 'sessions');
            $recentCutoff = CarbonImmutable::now()->subMinutes(5);
            $recentCutoffTimestamp = $recentCutoff->getTimestamp();

            $presenceRows = DB::table($sessionTable)
                ->select('user_id', DB::raw('MAX(last_activity) as last_activity'))
                ->whereNotNull('user_id')
                ->groupBy('user_id');

            /** @var Collection<int, User> $users */
            $users = User::query()
                ->select([
                    'users.id',
                    'users.name',
                    'users.role',
                    'session_presence.last_activity',
                ])
                ->joinSub($presenceRows, 'session_presence', function ($join): void {
                    $join->on('session_presence.user_id', '=', 'users.id');
                })
                ->where('users.organization_id', $organizationId)
                ->where('users.is_active', true)
                ->orderByRaw('CASE WHEN session_presence.last_activity >= ? THEN 1 ELSE 0 END DESC', [$recentCutoffTimestamp])
                ->orderByDesc('session_presence.last_activity')
                ->get()
                ->map(function (User $user) use ($recentCutoffTimestamp): User {
                    $lastActivityTimestamp = (int) $user->getAttribute('last_activity');
                    $lastActivityAt = CarbonImmutable::createFromTimestamp($lastActivityTimestamp);
                    $isAttendant = $user->isAttendant();

                    $user->setAttribute('role', User::roleLabel($user->role));
                    $user->setAttribute('is_attendant', $isAttendant);
                    $user->setAttribute('last_activity_at', $lastActivityAt->format('d/m/Y H:i:s'));
                    $user->setAttribute('has_active_session', true);
                    $user->setAttribute('is_recently_active', $lastActivityTimestamp >= $recentCutoffTimestamp);

                    return $user;
                });

            return [
                'web_sessions_total' => $users->count(),
                'recently_active_total' => $users->where('is_recently_active', true)->count(),
                'attendants_web_sessions_total' => $users->where('is_attendant', true)->count(),
                'attendants_recently_active_total' => $users
                    ->where('is_attendant', true)
                    ->where('is_recently_active', true)
                    ->count(),
                'users' => $users
                    ->map(fn (User $user): array => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'role' => (string) $user->getAttribute('role'),
                        'is_attendant' => (bool) $user->getAttribute('is_attendant'),
                        'last_activity_at' => (string) $user->getAttribute('last_activity_at'),
                        'has_active_session' => (bool) $user->getAttribute('has_active_session'),
                        'is_recently_active' => (bool) $user->getAttribute('is_recently_active'),
                    ])
                    ->values()
                    ->all(),
            ];
        } catch (\Throwable) {
            return $emptyPresence;
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403);
    }

    private function bytesFromPhpIni(string|false $value): int
    {
        if ($value === false || $value === '-1') {
            return -1;
        }

        $value = trim($value);
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function bytesToMegabytes(int|float $bytes): float
    {
        return round($bytes / 1024 / 1024, 1);
    }

    private function bytesToGigabytes(int|float $bytes): float
    {
        return round($bytes / 1024 / 1024 / 1024, 2);
    }

    /**
     * @return array{total_gb:?float, used_gb:?float, free_gb:?float, used_percent:?int}
     */
    private function serverMemorySnapshot(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return $this->windowsMemorySnapshot();
        }

        return $this->linuxMemorySnapshot();
    }

    /**
     * @return array{total_gb:?float, used_gb:?float, free_gb:?float, used_percent:?int}
     */
    private function linuxMemorySnapshot(): array
    {
        $path = '/proc/meminfo';

        if (! is_readable($path)) {
            return $this->emptyMemorySnapshot();
        }

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^([A-Za-z_()]+):\s+(\d+)\s+kB$/', $line, $matches)) {
                $values[$matches[1]] = (int) $matches[2] * 1024;
            }
        }

        $total = $values['MemTotal'] ?? null;
        $available = $values['MemAvailable'] ?? ($values['MemFree'] ?? null);

        if (! $total || $available === null) {
            return $this->emptyMemorySnapshot();
        }

        return $this->memorySnapshotFromBytes($total, max(0, $total - $available), $available);
    }

    /**
     * @return array{total_gb:?float, used_gb:?float, free_gb:?float, used_percent:?int}
     */
    private function windowsMemorySnapshot(): array
    {
        $output = $this->runSystemCommand('wmic OS get FreePhysicalMemory,TotalVisibleMemorySize /Value');

        if (! $output) {
            return $this->emptyMemorySnapshot();
        }

        preg_match('/FreePhysicalMemory=(\d+)/i', $output, $freeMatch);
        preg_match('/TotalVisibleMemorySize=(\d+)/i', $output, $totalMatch);

        $total = isset($totalMatch[1]) ? (int) $totalMatch[1] * 1024 : null;
        $free = isset($freeMatch[1]) ? (int) $freeMatch[1] * 1024 : null;

        if (! $total || $free === null) {
            return $this->emptyMemorySnapshot();
        }

        return $this->memorySnapshotFromBytes($total, max(0, $total - $free), $free);
    }

    /**
     * @return array{total_gb:?float, used_gb:?float, free_gb:?float, used_percent:?int}
     */
    private function memorySnapshotFromBytes(int $total, int $used, int $free): array
    {
        return [
            'total_gb' => $this->bytesToGigabytes($total),
            'used_gb' => $this->bytesToGigabytes($used),
            'free_gb' => $this->bytesToGigabytes($free),
            'used_percent' => $total > 0 ? min(100, (int) round(($used / $total) * 100)) : null,
        ];
    }

    /**
     * @return array{total_gb:null, used_gb:null, free_gb:null, used_percent:null}
     */
    private function emptyMemorySnapshot(): array
    {
        return [
            'total_gb' => null,
            'used_gb' => null,
            'free_gb' => null,
            'used_percent' => null,
        ];
    }

    private function cpuUsagePercent(): ?int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $output = $this->runSystemCommand('wmic cpu get LoadPercentage /Value');

            if ($output && preg_match('/LoadPercentage=(\d+)/i', $output, $matches)) {
                return min(100, max(0, (int) $matches[1]));
            }

            return null;
        }

        return $this->linuxCpuUsagePercent();
    }

    private function linuxCpuUsagePercent(): ?int
    {
        $first = $this->readLinuxCpuStat();

        if (! $first) {
            return null;
        }

        usleep(120000);
        $second = $this->readLinuxCpuStat();

        if (! $second) {
            return null;
        }

        $idleDelta = $second['idle'] - $first['idle'];
        $totalDelta = $second['total'] - $first['total'];

        if ($totalDelta <= 0) {
            return null;
        }

        return min(100, max(0, (int) round((1 - ($idleDelta / $totalDelta)) * 100)));
    }

    /**
     * @return array{idle:int,total:int}|null
     */
    private function readLinuxCpuStat(): ?array
    {
        $content = is_readable('/proc/stat') ? file_get_contents('/proc/stat') : false;
        $line = $content ? strtok($content, PHP_EOL) : false;

        if (! $line || ! str_starts_with($line, 'cpu ')) {
            return null;
        }

        $parts = array_values(array_filter(explode(' ', trim($line)), fn ($part) => $part !== 'cpu'));
        $numbers = array_map('intval', $parts);

        if (count($numbers) < 4) {
            return null;
        }

        $idle = ($numbers[3] ?? 0) + ($numbers[4] ?? 0);

        return [
            'idle' => $idle,
            'total' => array_sum($numbers),
        ];
    }

    private function runSystemCommand(string $command): ?string
    {
        if (! function_exists('shell_exec')) {
            return null;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        if (in_array('shell_exec', $disabled, true)) {
            return null;
        }

        try {
            $output = @shell_exec($command . ' 2>NUL');
        } catch (\Throwable) {
            return null;
        }

        return is_string($output) && trim($output) !== '' ? $output : null;
    }
}
