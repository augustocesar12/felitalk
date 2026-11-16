<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileSchedulingController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ErproSchedulingClient $erpro,
    ) {}

    public function appointments(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        try {
            $remote = $this->erpro->get($user->organization, $user, 'appointments', $data);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage(), ['X-Scheduling-Error' => $exception->errorCode]);
        }

        return response()->json($remote);
    }
}
