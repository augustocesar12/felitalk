<?php

namespace App\Http\Controllers;

use App\Jobs\NotifyDigitalBuyerPassword;
use App\Jobs\SendDigitalBuyerOtp;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalBuyerIdentity;
use App\Services\DigitalSales\DigitalBuyerOtp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class DigitalBuyerAuthController extends Controller
{
    private function organization(int $organization): Organization
    {
        return Organization::where('is_active', true)->findOrFail($organization);
    }

    private function page(int $organization, string $mode, array $data = [])
    {
        return response()->view('digital-portal.buyer-auth', [
            'organization' => $this->organization($organization), 'mode' => $mode, ...$data,
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function notify(int $organization, int $account, bool $reset = false): void
    {
        try {
            NotifyDigitalBuyerPassword::dispatch($organization, $account, $reset);
        } catch (Throwable) {
            Log::warning('Digital buyer confirmation could not be queued', ['organization_id' => $organization]);
        }
    }

    public function activateForm(Request $request, int $organization, DigitalBuyerIdentity $identity)
    {
        $pending = $request->session()->get('digital_buyer_activation', []);
        abort_unless($identity->enabled($organization) && ($pending['organization'] ?? null) === $organization
            && ($pending['expires'] ?? 0) > now()->timestamp
            && $identity->activationGrant($pending['link'], $organization, $pending['email']), 410);

        return $this->page($organization, 'activate', ['email' => $pending['email']]);
    }

    public function activate(Request $request, int $organization, DigitalBuyerIdentity $identity)
    {
        $this->activateForm($request, $organization, $identity);
        $data = $request->validate(['password' => ['required', 'string', 'min:15', 'max:128', 'confirmed']]);
        $pending = $request->session()->get('digital_buyer_activation');
        $account = $identity->activate($pending['link'], $organization, $pending['email'], $data['password']);
        abort_unless($account, 410);
        $identity->startSession($request, $account);
        $this->notify($organization, $account->id);

        return redirect()->route('digital-portal.materials');
    }

    public function passwordForm(int $organization)
    {
        return $this->page($organization, 'login');
    }

    public function login(Request $request, int $organization, DigitalBuyerIdentity $identity)
    {
        $this->organization($organization);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:128']]);
        $email = mb_strtolower(trim($data['email']));
        $key = 'digital-buyer-password:'.hash('sha256', $organization.':'.$email);
        abort_if(RateLimiter::tooManyAttempts($key, 10), 429);
        RateLimiter::hit($key, 900);
        $account = $identity->account($organization, $email);
        if (! $account || ! Hash::driver('argon2id')->check($data['password'], $account->password)) {
            return back()->withErrors(['email' => 'E-mail ou senha inválidos.'])->withInput(['email' => $email]);
        }
        RateLimiter::clear($key);
        $identity->startSession($request, $account);

        return redirect()->route('digital-portal.materials');
    }

    public function forgot(int $organization)
    {
        return $this->page($organization, 'forgot');
    }

    public function requestOtp(Request $request, int $organization, DigitalBuyerIdentity $identity, DigitalBuyerOtp $otp)
    {
        $this->organization($organization);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));
        $account = $identity->account($organization, $email);
        if ($account && ($id = $otp->request($account))) {
            try {
                SendDigitalBuyerOtp::dispatch($organization, $account->id, $id);
            } catch (Throwable) {
                Log::warning('Digital buyer OTP could not be queued', ['organization_id' => $organization]);
            }
        }
        $request->session()->put('digital_buyer_reset.'.$organization, $email);

        return redirect()->route('digital-portal.buyer.reset', $organization)
            ->with('status', 'Se a conta estiver cadastrada, enviaremos um código pelo WhatsApp. Aguarde até um minuto para solicitar outro.');
    }

    public function resetForm(Request $request, int $organization)
    {
        abort_unless($request->session()->has('digital_buyer_reset.'.$organization), 403);

        return $this->page($organization, 'reset');
    }

    public function reset(Request $request, int $organization, DigitalBuyerIdentity $identity, DigitalBuyerOtp $otp)
    {
        $this->organization($organization);
        $email = $request->session()->get('digital_buyer_reset.'.$organization);
        abort_unless(is_string($email), 403);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:15', 'max:128', 'confirmed'],
        ]);
        $code = $request->input('code');
        $account = $identity->account($organization, $email);
        if (! is_string($code) || ! preg_match('/^\d{6}$/D', $code) || ! $account || ! $otp->reset($account, $code, $data['password'])) {
            return back()->withErrors(['code' => 'Código inválido ou expirado.']);
        }
        $request->session()->forget(['digital_buyer_reset.'.$organization, 'digital_portal']);
        $request->session()->regenerate();
        $this->notify($organization, $account->id, true);

        return redirect()->route('digital-portal.buyer.password', $organization)->with('status', 'Senha redefinida. Entre com sua nova senha.');
    }
}
