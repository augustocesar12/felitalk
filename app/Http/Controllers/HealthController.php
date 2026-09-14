<?php

namespace App\Http\Controllers;

use App\Services\Operations\ReadinessProbe;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    public function ready(ReadinessProbe $probe): JsonResponse
    {
        $result = $probe->run();

        return response()->json([
            'status' => $result['ready'] ? 'ready' : 'not_ready',
            'checks' => $result['checks'],
        ], $result['ready'] ? 200 : 503);
    }

    public function release(): JsonResponse
    {
        return response()->json([
            'release' => config('release.name'),
            'commit_sha' => config('release.commit_sha'),
            'built_at' => config('release.built_at'),
            'environment' => app()->environment(),
        ]);
    }
}
