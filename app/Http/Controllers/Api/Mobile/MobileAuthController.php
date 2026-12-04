<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Mobile\ErproMobileIdentityProvisioner;
use App\Services\Mobile\MobileAccessPolicy;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function erproExchange(Request $request, ErproSchedulingClient $erpro, SchedulingAccess $access,
        MobileAccessPolicy $mobileAccess, ErproMobileIdentityProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'ticket' => ['required', 'string', 'size:80'],
            'tenant_external_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);
        $organization = Organization::query()->where('licensing_external_id', $data['tenant_external_id'])->first();
        abort_unless($organization && $mobileAccess->allowsOrganization($organization), 403);
        try {
            $remote = $erpro->redeemMobileTicket($organization, $data['ticket']);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
        abort_unless(($remote['tenant_external_id'] ?? null) === $data['tenant_external_id'], 403);
        $user = $provisioner->provision($organization, $remote['user'] ?? []);
        abort_unless($access->enabledForOrganization($user), 403);
        $token = $user->createToken('mobile:erpro:'.$data['device_name'], ['mobile'], now()->addHours(8));

        return response()->json(['token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toISOString(),
            'user' => $this->userPayload($user)])->header('Cache-Control', 'no-store');
    }

    public function login(Request $request, MobileAccessPolicy $mobileAccess): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $user = User::query()->with('organization')->where('email', Str::lower(trim($input['email'])))->first();
        if (! $user || ! Hash::check($input['password'], $user->password)
            || ! $mobileAccess->allows($user)) {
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
        $token = $request->user()->currentAccessToken();
        if ($token) {
            DB::table('mobile_push_devices')->where('user_id', $request->user()->id)
                ->where('access_token_id', $token->id)->delete();
            $token->delete();
        }

        return response()->json(['ok' => true]);
    }

    private function userPayload(User $user): array
    {
        $user->loadMissing('organization.license');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'organization' => ['id' => $user->organization_id, 'name' => $user->organization?->name],
            'capabilities' => app(MobileAccessPolicy::class)->capabilities($user),
        ];
    }
}
