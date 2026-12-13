<?php

namespace App\Http\Controllers;

use App\Services\Automation\SharedGuidedGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SharedGuidedGatewayController extends Controller
{
    public function resolve(Request $request, SharedGuidedGateway $gateway): JsonResponse
    {
        return response()->json($gateway->resolve($request))->header('Cache-Control', 'no-store');
    }
}
