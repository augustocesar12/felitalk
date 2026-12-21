<?php

namespace App\Http\Controllers;

use App\Jobs\SendDigitalPortalLogin;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalPortalAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class DigitalPortalController extends Controller
{
    public function login(Request $request, int $organization, DigitalPortalAccess $portal)
    {
        $org = Organization::where('is_active', true)->findOrFail($organization);

        if ($portal->hasSession($request) && (int) $request->session()->get('digital_portal.organization_id') === $organization) {
            return redirect()->route('digital-portal.materials');
        }

        return response()->view('digital-portal.login', ['organization' => $org])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function requestLink(Request $request, int $organization)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));
        $key = 'digital-portal:'.hash('sha256', $organization.':'.$email);
        if (RateLimiter::tooManyAttempts($key, 3) === false
            && Organization::where('is_active', true)->whereKey($organization)->exists()) {
            RateLimiter::hit($key, 900);
            SendDigitalPortalLogin::dispatch($organization, $email);
        }

        return back()->with('status', 'Se houver acesso para este e-mail, você receberá um link.');
    }

    public function confirm(string $token)
    {
        return response()->view('digital-portal.confirm', ['token' => $token])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function consume(Request $request, string $token)
    {
        $record = DB::transaction(function () use ($token) {
            $record = DB::table('digital_portal_tokens')->where('token_hash', hash('sha256', $token))
                ->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($record, 410);
            abort_unless(Organization::where('is_active', true)->whereKey($record->organization_id)->exists(), 403);
            DB::table('digital_portal_tokens')->where('id', $record->id)->update(['used_at' => now()]);

            return $record;
        });
        $request->session()->regenerate();
        $request->session()->put('digital_portal', [
            'organization_id' => $record->organization_id, 'email' => $record->buyer_email,
            'expires_at' => now()->addMinutes(max(1, (int) config('digital_sales.portal_session_minutes')))->timestamp,
        ]);

        return redirect()->route('digital-portal.materials');
    }

    public function materials(Request $request, DigitalPortalAccess $portal)
    {
        $session = $request->session()->get('digital_portal');
        abort_unless($portal->hasSession($request), 403);
        $id = $session['organization_id'];
        abort_unless(Organization::where('is_active', true)->whereKey($id)->exists(), 403);
        $grants = DigitalAccessGrant::where('organization_id', $id)->where('buyer_email', $session['email'])
            ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get()
            ->filter(fn ($grant) => $portal->usable($grant));
        $products = DigitalProduct::where('organization_id', $id)
            ->whereIn('id', $grants->pluck('digital_product_id'))->get()->keyBy('id');
        $links = $grants->filter(fn ($g) => $products->has($g->digital_product_id))->map(fn ($g) => [
            'name' => $products[$g->digital_product_id]->name,
            'url' => route('digital-sales.download', ['grant' => $g->public_id]),
        ]);

        return response()->view('digital-portal.materials', compact('links'))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function logout(Request $request)
    {
        $request->session()->forget('digital_portal');
        $request->session()->regenerate();

        return redirect('/');
    }
}
