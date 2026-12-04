<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MobilePushDeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'installation' => ['required', 'uuid'],
            'token' => ['required', 'string', 'max:4096'],
        ]);
        $user = $request->user();
        $hash = hash('sha256', $data['token']);
        DB::transaction(function () use ($data, $hash, $user): void {
            DB::table('mobile_push_devices')->where('token_hash', $hash)
                ->where('installation', '!=', $data['installation'])->delete();
            DB::table('mobile_push_devices')->updateOrInsert(['installation' => $data['installation']], [
                'organization_id' => $user->organization_id, 'user_id' => $user->id,
                'access_token_id' => $user->currentAccessToken()->id,
                'token' => Crypt::encryptString($data['token']), 'token_hash' => $hash,
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $installation): JsonResponse
    {
        DB::table('mobile_push_devices')->where('installation', $installation)
            ->where('organization_id', $request->user()->organization_id)
            ->where('user_id', $request->user()->id)->delete();

        return response()->json(['ok' => true]);
    }
}
