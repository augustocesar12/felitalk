<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $email = Str::lower(trim((string) $credentials['email']));
        $credentialKey = 'login:credential:'.hash('sha256', $email.'|'.$request->ip());
        $ipKey = 'login:ip:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($credentialKey, 5) || RateLimiter::tooManyAttempts($ipKey, 20)) {
            $seconds = max(RateLimiter::availableIn($credentialKey), RateLimiter::availableIn($ipKey));
            throw ValidationException::withMessages(['email' => 'Muitas tentativas de acesso. Aguarde '.max(1, (int) ceil($seconds / 60)).' minuto(s) e tente novamente.']);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($credentialKey, 600);
            RateLimiter::hit($ipKey, 600);
            Log::warning('Login failed.', ['email_fingerprint' => substr(hash('sha256', $email), 0, 12), 'ip' => $request->ip()]);
            throw ValidationException::withMessages([
                'email' => 'As credenciais informadas nao conferem.',
            ]);
        }

        $domainOrganization = $request->attributes->get('domain_organization');
        if (! Auth::user()->is_active || ($domainOrganization && ! Auth::user()->isSuperAdmin() && Auth::user()->organization_id !== $domainOrganization->id)) {
            Auth::logout();
            RateLimiter::hit($credentialKey, 600);
            RateLimiter::hit($ipKey, 600);

            throw ValidationException::withMessages([
                'email' => 'As credenciais informadas nao conferem.',
            ]);
        }

        RateLimiter::clear($credentialKey);
        $request->session()->regenerate();

        if (Auth::user()->isSuperAdmin()) {
            return redirect()->route('platform.dashboard');
        }

        $organization = Auth::user()->organization;
        if ($organization && ! $organization->usesLegacyLocalLicensing()
            && app(\App\Services\Onboarding\OnboardingManager::class)->state($organization)->status !== 'completed') {
            return redirect()->intended(route('onboarding.show'));
        }

        return redirect()->intended(route('conversations.index'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
