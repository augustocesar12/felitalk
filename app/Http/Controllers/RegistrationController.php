<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Throwable;

class RegistrationController extends Controller
{
    public function create(Request $request): View
    {
        abort_if($request->attributes->has('domain_organization'), 404);

        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if($request->attributes->has('domain_organization'), 404);

        $data = $request->validate([
            'organization_name' => ['required', 'string', 'max:160'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'terms' => ['accepted'],
        ], [
            'terms.accepted' => 'Voce precisa aceitar os termos para criar a conta.',
        ]);

        $user = DB::transaction(function () use ($data): User {
            $organization = Organization::query()->create([
                'licensing_external_id' => (string) Str::uuid(),
                'name' => trim($data['organization_name']),
                'email' => Str::lower($data['email']),
                'timezone' => 'America/Sao_Paulo',
                'plan' => Organization::PLAN_ESSENTIAL,
                'settings' => [
                    'onboarding_status' => 'email_pending',
                    'onboarding_started_at' => now()->toIso8601String(),
                ],
                'is_active' => true,
                    'licensing_status' => 'pending_activation',
                    'provisioning_status' => 'pending',
            ]);

            $user = User::query()->create([
                'organization_id' => $organization->id,
                'name' => trim($data['name']),
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
                'role' => User::ROLE_ADMIN,
                'is_active' => true,
            ]);

            Department::query()->create([
                'organization_id' => $organization->id,
                'name' => 'Atendimento',
                'slug' => 'atendimento',
                'description' => 'Fila padrao para novos atendimentos recebidos pelo WhatsApp.',
                'color' => '#0f8f78',
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 1,
            ]);

            return $user;
        });

        $emailDeliveryFailed = false;

        try {
            event(new Registered($user));
        } catch (Throwable $exception) {
            $emailDeliveryFailed = true;

            Log::error('Company registration verification email failed.', [
                'user_id' => $user->id,
                'organization_id' => $user->organization_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        $response = redirect()->route('verification.notice');

        if ($emailDeliveryFailed) {
            $response->with('email_delivery_error', true);
        }

        return $response;
    }
}
