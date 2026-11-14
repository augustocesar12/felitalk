<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $user = User::query()->with('organization')->where('email', Str::lower(trim($input['email'])))->first();
        if (! $user || ! Hash::check($input['password'], $user->password)
            || ! $user->is_active || $user->isSuperAdmin()
            || ! in_array((int) $user->organization_id, config('mobile.pilot_organization_ids'), true)
            || ! $user->organization?->is_active || ! $user->organization->isCommerciallyAuthorized()) {
            throw ValidationException::withMessages(['email' => 'As credenciais informadas nao conferem.']);
        }

        $token = $user->createToken('mobile:'.$input['device_name'], ['mobile'], now()->addDays(30));

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toISOString(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user()->loadMissing('organization'))]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'organization' => ['id' => $user->organization_id, 'name' => $user->organization?->name],
        ];
    }
}
