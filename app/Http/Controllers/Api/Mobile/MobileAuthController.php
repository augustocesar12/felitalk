<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\User;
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
    public function erproExchange(Request $request, ErproSchedulingClient $erpro, SchedulingAccess $access): JsonResponse
    {
        $data = $request->validate([
            'ticket' => ['required', 'string', 'size:80'],
            'tenant_external_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);
        $organization = Organization::query()->where('licensing_external_id', $data['tenant_external_id'])->first();
        abort_unless($organization && $organization->is_active && $organization->isCommerciallyAuthorized()
            && in_array((int) $organization->id, config('mobile.pilot_organization_ids'), true), 403);
        try {
            $remote = $erpro->redeemMobileTicket($organization, $data['ticket']);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
        abort_unless(($remote['tenant_external_id'] ?? null) === $data['tenant_external_id'], 403);
        $identity = $remote['user'] ?? [];
        $erproId = (string) ($identity['id'] ?? '');
        $email = Str::lower(trim((string) ($identity['email'] ?? '')));
        $role = $identity['role'] ?? null;
        abort_unless($erproId !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)
            && in_array($role, [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ATTENDANT], true), 403);

        $user = DB::transaction(function () use ($organization, $identity, $erproId, $email, $role) {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $reference = ExternalReference::query()->where([
                'organization_id' => $organization->id, 'entity_type' => User::class,
                'system' => 'erpro', 'resource_type' => 'user', 'external_id' => $erproId,
            ])->first();
            $user = $reference ? User::query()->findOrFail($reference->entity_id) : null;
            abort_if($user && ((int) $user->organization_id !== (int) $organization->id || ! $user->is_active || $user->role !== $role),
                403, 'O vínculo deste usuário precisa ser revisado pelo administrador.');
            if (! $user) {
                $internalEmail = 'erpro-'.substr(hash('sha256', $organization->id.':'.$erproId), 0, 32).'@mobile.felitalk.invalid';
                $user = User::create(['organization_id' => $organization->id, 'name' => (string) ($identity['name'] ?? $email),
                    'email' => $internalEmail, 'password' => Str::random(64), 'role' => $role, 'is_active' => true]);
            }
            if (! $reference) {
                ExternalReference::create(['organization_id' => $organization->id, 'entity_type' => User::class,
                    'entity_id' => $user->id, 'system' => 'erpro', 'resource_type' => 'user', 'external_id' => $erproId]);
            }

            return $user;
        }, 3);
        abort_unless($access->enabledForOrganization($user), 403);
        $token = $user->createToken('mobile:erpro:'.$data['device_name'], ['mobile'], now()->addHours(8));

        return response()->json(['token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toISOString(),
            'user' => $this->userPayload($user)])->header('Cache-Control', 'no-store');
    }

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
