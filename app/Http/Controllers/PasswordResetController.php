<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Mail\InstanceMailService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly InstanceMailService $instanceMailService,
    ) {
    }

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

        if ($user) {
            $token = Password::broker()->createToken($user);
            $resetUrl = route('password.reset.form', [
                'token' => $token,
                'email' => $user->email,
            ]);

            $this->instanceMailService->sendPasswordResetForUser($user, $resetUrl);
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
                'email' => 'Nao foi possivel redefinir a senha com este link.',
            ]);
        }

        return redirect()->route('login')->with('success', 'Senha redefinida com sucesso. Voce ja pode entrar.');
    }
}
