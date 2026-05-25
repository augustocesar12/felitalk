<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
            return match ((string) config('session.driver', 'database')) {
                'database' => $this->databasePresenceSnapshot($organizationId, $emptyPresence),
                'file' => $this->filePresenceSnapshot($organizationId, $emptyPresence),
                default => $emptyPresence,
            };
        } catch (\Throwable) {
            return $emptyPresence;
        }
    }

    /**
     * @param array{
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
     * } $emptyPresence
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
    private function databasePresenceSnapshot(int $organizationId, array $emptyPresence): array
    {
        $sessionTable = (string) config('session.table', 'sessions');

        /** @var Collection<int, int> $activityByUser */
        $activityByUser = DB::table($sessionTable)
            ->select('user_id', DB::raw('MAX(last_activity) as last_activity'))
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->pluck('last_activity', 'user_id')
            ->map(fn ($lastActivity): int => (int) $lastActivity);

        return $this->buildPresenceSnapshot($organizationId, $activityByUser, $emptyPresence);
    }

    /**
     * @param array{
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
     * } $emptyPresence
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
    private function filePresenceSnapshot(int $organizationId, array $emptyPresence): array
    {
        $sessionPath = (string) config('session.files');

        if (! is_dir($sessionPath)) {
            return $emptyPresence;
        }

        $activeCutoffTimestamp = CarbonImmutable::now()
            ->subMinutes((int) config('session.lifetime', 120))
            ->getTimestamp();

        $activityByUser = collect();

        foreach (File::files($sessionPath) as $sessionFile) {
            $lastActivityTimestamp = $sessionFile->getMTime();

            if ($lastActivityTimestamp < $activeCutoffTimestamp) {
                continue;
            }

            $attributes = $this->sessionAttributesFromFile($sessionFile->getPathname());
            $userId = $this->extractUserIdFromSessionAttributes($attributes);

            if (! $userId) {
                continue;
            }

            $currentTimestamp = (int) $activityByUser->get($userId, 0);

            if ($lastActivityTimestamp > $currentTimestamp) {
                $activityByUser->put($userId, $lastActivityTimestamp);
            }
        }

        /** @var Collection<int, int> $activityByUser */
        $activityByUser = $activityByUser->map(fn ($lastActivity): int => (int) $lastActivity);

        return $this->buildPresenceSnapshot($organizationId, $activityByUser, $emptyPresence);
    }

    /**
     * @param Collection<int, int> $activityByUser
     * @param array{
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
     * } $emptyPresence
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
    private function buildPresenceSnapshot(int $organizationId, Collection $activityByUser, array $emptyPresence): array
    {
        if ($activityByUser->isEmpty()) {
            return $emptyPresence;
        }

        $recentCutoffTimestamp = CarbonImmutable::now()->subMinutes(5)->getTimestamp();

        $users = User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('id', $activityByUser->keys()->all())
            ->get(['id', 'name', 'role'])
            ->map(function (User $user) use ($activityByUser, $recentCutoffTimestamp): array {
                $lastActivityTimestamp = (int) $activityByUser->get($user->id, 0);

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'role' => User::roleLabel($user->role),
                    'is_attendant' => $user->isAttendant(),
                    'last_activity_at' => CarbonImmutable::createFromTimestamp($lastActivityTimestamp)->format('d/m/Y H:i:s'),
                    'last_activity_timestamp' => $lastActivityTimestamp,
                    'has_active_session' => true,
                    'is_recently_active' => $lastActivityTimestamp >= $recentCutoffTimestamp,
                ];
            })
            ->sortByDesc(fn (array $user): int => ($user['is_recently_active'] ? 1_000_000_000_000 : 0) + $user['last_activity_timestamp'])
            ->values();

        return [
            'web_sessions_total' => $users->count(),
            'recently_active_total' => $users->where('is_recently_active', true)->count(),
            'attendants_web_sessions_total' => $users->where('is_attendant', true)->count(),
            'attendants_recently_active_total' => $users
                ->where('is_attendant', true)
                ->where('is_recently_active', true)
                ->count(),
            'users' => $users
                ->map(fn (array $user): array => [
                    'id' => $user['id'],
                    'name' => $user['name'],
                    'role' => $user['role'],
                    'is_attendant' => $user['is_attendant'],
                    'last_activity_at' => $user['last_activity_at'],
                    'has_active_session' => $user['has_active_session'],
                    'is_recently_active' => $user['is_recently_active'],
                ])
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionAttributesFromFile(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }

        $payload = File::get($path);

        if ($payload === '') {
            return [];
        }

        if ((bool) config('session.encrypt', false)) {
            $payload = app('encrypter')->decryptString($payload);
        }

        if ((string) config('session.serialization', 'json') === 'json') {
            $attributes = json_decode($payload, true);

            return is_array($attributes) ? $attributes : [];
        }

        $attributes = @unserialize($payload);

        return is_array($attributes) ? $attributes : [];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function extractUserIdFromSessionAttributes(array $attributes): ?int
    {
        foreach ($attributes as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'login_') || ! is_numeric($value)) {
                continue;
            }

            return (int) $value;
        }

        return null;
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
