<?php

namespace App\Http\Controllers;

use App\Mail\AccountAccessConfirmedMail;
use App\Models\User;
use App\Services\Mail\InstanceMailService;
use App\Services\Mail\PlatformBrevoMailService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly InstanceMailService $instanceMailService,
        private readonly PlatformBrevoMailService $platformMailService,
    ) {}

    public function showForgotForm(): View
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::query()
            ->where('email', $validated['email'])
            ->where('is_active', true)
            ->first();
        $domainOrganization = $request->attributes->get('domain_organization');
        if ($user && $domainOrganization && $user->organization_id !== $domainOrganization->id) {
            $user = null;
        }

        if (! $user) {
            Log::info('Password reset requested for unknown or inactive user.', [
                'email_domain' => $this->domainFromEmail((string) $validated['email']),
            ]);

            return back()->with('success', 'Se o e-mail existir e estiver ativo, enviaremos as instrucoes de redefinicao.');
        }

        try {
            $token = Password::broker()->createToken($user);
            $resetUrl = route('password.reset.form', [
                'token' => $token,
                'email' => $user->email,
            ]);

            $sent = $this->platformMailService->isConfigured()
                ? (bool) $this->platformMailService->sendPasswordReset($user, $resetUrl)
                : $this->instanceMailService->sendPasswordResetForUser($user, $resetUrl);

            Log::info('Password reset email processed.', [
                'user_id' => $user->id,
                'organization_id' => $user->organization_id,
                'email_domain' => $this->domainFromEmail($user->email),
                'sent' => $sent,
            ]);
        } catch (Throwable $exception) {
            Log::error('Password reset email failed.', [
                'user_id' => $user->id,
                'organization_id' => $user->organization_id,
                'email_domain' => $this->domainFromEmail($user->email),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', 'Se o e-mail existir e estiver ativo, enviaremos as instrucoes de redefinicao.');
    }

    public function showResetForm(Request $request, string $token): View
    {
        $this->ensureResetBelongsToDomain($request, (string) $request->string('email'));

        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->string('email'),
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);
        $this->ensureResetBelongsToDomain($request, $validated['email']);

        $status = Password::broker()->reset(
            $validated,
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => 'Não foi possível redefinir a senha com este link.',
            ]);
        }

        $user = User::query()->where('email', $validated['email'])->first();
        $emailDeliveryFailed = false;
        if ($user) {
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                event(new Verified($user));
                $this->advanceOnboardingAfterVerification($user);
            }

            try {
                $confirmation = new AccountAccessConfirmedMail($user, $this->accessUrl($user));
                if ($this->platformMailService->isConfigured()) {
                    $this->platformMailService->send(
                        $user->email,
                        $user->name,
                        $confirmation->build()->subject,
                        $confirmation->render(),
                    );
                } else {
                    Mail::to($user->email)->send($confirmation);
                }
            } catch (Throwable $exception) {
                $emailDeliveryFailed = true;
                Log::error('Password change notice delivery failed.', [
                    'user_id' => $user->id,
                    'organization_id' => $user->organization_id,
                    'exception' => $exception::class,
                ]);
            }
        }

        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $response = redirect()->route('login')->with('success', 'Senha redefinida com sucesso. Você já pode entrar.');

        return $emailDeliveryFailed
            ? $response->with('email_delivery_error', true)
            : $response;
    }

    private function domainFromEmail(string $email): ?string
    {
        return str_contains($email, '@') ? Str::of($email)->after('@')->lower()->toString() : null;
    }

    private function ensureResetBelongsToDomain(Request $request, string $email): void
    {
        $domainOrganization = $request->attributes->get('domain_organization');
        if (! $domainOrganization) {
            return;
        }

        $belongsToDomain = User::query()
            ->where('email', $email)
            ->where('organization_id', $domainOrganization->id)
            ->exists();
        abort_unless($belongsToDomain, 404);
    }

    private function advanceOnboardingAfterVerification(User $user): void
    {
        $organization = $user->organization;
        if (! $organization || ! $user->isAdmin()) {
            return;
        }

        $settings = $organization->settings ?? [];
        if (($settings['onboarding_status'] ?? null) === 'email_pending') {
            $settings['onboarding_status'] = 'whatsapp_pending';
        }
        $settings['email_verified_at'] = now()->toIso8601String();
        $organization->forceFill(['settings' => $settings])->save();
    }

    private function accessUrl(User $user): string
    {
        $domain = $user->organization?->domains()
            ->where('is_primary', true)
            ->where('status', 'active')
            ->first();

        return $domain ? 'https://'.$domain->domain : rtrim((string) config('app.url'), '/');
    }
}
