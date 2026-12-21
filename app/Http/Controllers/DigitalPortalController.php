<?php

namespace App\Http\Controllers;

use App\Jobs\SendDigitalPortalLogin;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalBuyerIdentity;
use App\Services\DigitalSales\DigitalPortalAccess;
use App\Support\PhoneNumber;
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

    public function direct()
    {
        return response()->view('digital-portal.direct-login')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function directConsume(Request $request, DigitalPortalAccess $portal)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/^[A-Za-z0-9]{64}$/D'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $key = 'direct-login:'.hash('sha256', $data['token'].':'.$request->ip());
        $tokenKey = 'direct-login-token:'.hash('sha256', $data['token']);
        abort_if(RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($tokenKey, 20), 429);
        RateLimiter::hit($key, 900);
        RateLimiter::hit($tokenKey, 900);
        $link = DB::table('digital_buyer_links')->where('token_hash', hash('sha256', $data['token']))
            ->whereNull('revoked_at')->first();
        $grant = $link ? DigitalAccessGrant::where('organization_id', $link->organization_id)
            ->find($link->digital_access_grant_id) : null;
        $email = mb_strtolower(trim($data['email']));
        if (! $grant || ! hash_equals(mb_strtolower((string) $grant->buyer_email), $email)
            || ! Organization::whereKey($grant->organization_id)->where('is_active', true)->exists()
            || ! $portal->usable($grant)) {
            return response()->view('digital-portal.direct-login', [
                'token' => $data['token'],
                'loginError' => 'Não foi possível validar o acesso. Confira os dados ou fale com a empresa.',
            ], 403)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $identity = app(DigitalBuyerIdentity::class);
        if ($identity->account((int) $grant->organization_id, $email)) {
            return redirect()->route('digital-portal.buyer.password', $grant->organization_id)->withInput(['email' => $email]);
        }
        if ($identity->enabled((int) $grant->organization_id) && $identity->recoveryDestination($grant)) {
            abort_unless($identity->activationGrant($link->id, $grant->organization_id, $email), 410, 'Solicite um novo convite à empresa.');
            $request->session()->regenerate();
            $request->session()->forget('digital_portal');
            $request->session()->put('digital_buyer_activation', [
                'link' => $link->id, 'organization' => (int) $grant->organization_id,
                'email' => $email, 'expires' => now()->addMinutes(15)->timestamp,
            ]);

            return redirect()->route('digital-portal.buyer.activate', $grant->organization_id);
        }
        RateLimiter::clear($key);
        RateLimiter::clear($tokenKey);
        $request->session()->regenerate();
        $request->session()->put('digital_portal', [
            'organization_id' => $grant->organization_id,
            'email' => $email,
            'expires_at' => now()->addMinutes(max(1, (int) config('digital_sales.portal_session_minutes')))->timestamp,
            'buyer_link_id' => $link->id,
        ]);

        return redirect()->route('digital-portal.materials');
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
        if (app(DigitalBuyerIdentity::class)->account($record->organization_id, $record->buyer_email)) {
            return redirect()->route('digital-portal.buyer.password', $record->organization_id);
        }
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
        $organization = Organization::where('is_active', true)->findOrFail($id);
        $grants = DigitalAccessGrant::where('organization_id', $id)->where('buyer_email', $session['email'])
            ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get()
            ->filter(fn ($grant) => $portal->usable($grant) && $portal->matchesBuyer($grant));
        $products = DigitalProduct::where('organization_id', $id)
            ->whereIn('id', $grants->pluck('digital_product_id'))
            ->with(['components' => fn ($q) => $q->where('digital_products.organization_id', $id)
                ->where('digital_products.kind', 'file')])->get()->keyBy('id');
        $links = $grants->filter(fn ($g) => $products->has($g->digital_product_id))->map(function ($g) use ($products) {
            $product = $products[$g->digital_product_id];
            $children = $product->isBundle() ? $product->components->map(fn ($file) => [
                'name' => $file->name,
                'url' => route('digital-sales.bundle-file', ['grant' => $g->public_id, 'product' => $file->id]),
                'key' => $g->public_id.':'.$file->id,
            ])->all() : [];

            return [
                'name' => $product->name,
                'url' => route('digital-sales.download', ['grant' => $g->public_id]),
                'key' => $g->public_id.':'.$product->id,
                'bundle' => $product->isBundle(),
                'children' => $children,
                'date' => $g->created_at?->format('d/m/Y'),
            ];
        })->sortBy('name')->values();
        $query = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'material' => ['nullable', 'string', 'max:100']]);
        $search = trim($query['q'] ?? '');
        // Resolve the viewer only against the authorized library, never against a
        // URL or file path provided by the visitor.
        $files = $links->flatMap(fn ($link) => $link['bundle'] ? $link['children'] : [$link]);
        $selected = $files->firstWhere('key', $query['material'] ?? '');
        if ($search !== '') {
            $matches = fn ($name) => mb_stripos($name, $search) !== false;
            $links = $links->map(function ($link) use ($matches) {
                if (! $matches($link['name'])) {
                    $link['children'] = array_values(array_filter($link['children'], fn ($child) => $matches($child['name'])));
                }

                return $link;
            })->filter(fn ($link) => $matches($link['name']) || count($link['children']) > 0)->values();
        }
        $account = app(DigitalBuyerIdentity::class)->account($id, $session['email']);
        $orders = DigitalOrder::where('organization_id', $id)->where('buyer_email', $session['email'])
            ->when($account, fn ($q) => $q->whereIn('id', DigitalOrder::where('organization_id', $id)->where('buyer_email', $session['email'])
                ->get()->filter(fn ($order) => PhoneNumber::normalize($order->buyer_phone) === $account->phone)->pluck('id')))
            ->with('items')->latest('id')->paginate(15, ['*'], 'history')->withQueryString();

        return response()->view('digital-portal.materials', compact('organization', 'links', 'search', 'selected', 'orders', 'files'))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function logout(Request $request)
    {
        $org = $request->session()->get('digital_portal.organization_id');
        $request->session()->forget(['digital_portal', 'digital_buyer_activation', 'digital_buyer_reset']);
        $request->session()->regenerate();

        return $org ? redirect()->route('digital-portal.login', $org) : redirect('/');
    }
}
