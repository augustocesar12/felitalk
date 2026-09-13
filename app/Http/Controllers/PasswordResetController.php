<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Mail\InstanceMailService;
use App\Services\Mail\PlatformBrevoMailService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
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

        return redirect()->route('login')->with('success', 'Senha redefinida com sucesso. Você já pode entrar.');
    }

    private function domainFromEmail(string $email): ?string
    {
        return str_contains($email, '@') ? Str::of($email)->after('@')->lower()->toString() : null;
    }
}
