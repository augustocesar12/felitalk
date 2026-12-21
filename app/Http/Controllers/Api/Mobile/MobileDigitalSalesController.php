<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Services\DigitalSales\DigitalAsaasService;
use App\Services\DigitalSales\DigitalCatalogService;
use App\Services\Features\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileDigitalSalesController extends Controller
{
    private function organizationId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin() && $user->organization
            && app(EntitlementService::class)->allows($user->organization, 'digital_sales'), 403);

        return (int) $user->organization_id;
    }

    public function index(Request $request): JsonResponse
    {
        $id = $this->organizationId($request);

        return response()->json([
            'departments' => Department::where('organization_id', $id)->where('payment_enabled', true)
                ->where('payment_provider', 'asaas')->get()->filter(fn ($d) => $d->paymentProviderIsValidated())
                ->values()->map(fn ($d) => $d->only(['id', 'name'])),
            'products' => DigitalProduct::where('organization_id', $id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'price_cents']),
            'orders' => DigitalOrder::where('organization_id', $id)->latest('id')->limit(50)
                ->get(['id', 'public_id', 'buyer_name', 'total_cents', 'status', 'payment_url']),
            'courtesies' => DigitalAccessGrant::where('organization_id', $id)->where('source', 'courtesy')
                ->latest('id')->limit(50)->get(['id', 'buyer_email', 'digital_product_id', 'revoked_at', 'expires_at']),
        ])->header('Cache-Control', 'no-store');
    }

    public function order(Request $request, DigitalCatalogService $catalog): JsonResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_email' => ['required', 'email', 'max:255'],
            'buyer_phone' => ['nullable', 'string', 'max:32'],
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'integer', 'distinct'],
        ]);
        $order = $catalog->createOrder($id, $request->user()->id, [
            'name' => $data['buyer_name'], 'email' => $data['buyer_email'], 'phone' => $data['buyer_phone'] ?? null,
        ], $data['products']);

        return response()->json(['data' => $order->only(['id', 'public_id', 'status', 'total_cents'])], 201);
    }

    public function charge(Request $request, int $order, DigitalAsaasService $asaas): JsonResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate(['department_id' => ['required', 'integer'],
            'document' => ['required', 'string', 'regex:/^[0-9.\\/-]{11,20}$/']]);
        $document = preg_replace('/\\D+/', '', $data['document']);
        abort_unless(in_array(strlen($document), [11, 14], true), 422);
        $sale = DigitalOrder::where('organization_id', $id)->findOrFail($order);
        $department = Department::where('organization_id', $id)->findOrFail($data['department_id']);
        $sale = $asaas->createCharge($sale, $department, $document);

        return response()->json(['data' => $sale->only(['id', 'status', 'payment_url'])]);
    }

    public function link(Request $request, int $grant): JsonResponse
    {
        $id = $this->organizationId($request);
        $access = DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant);
        abort_unless($access->isUsable(), 410);
        abort_unless(filter_var($access->buyer_email, FILTER_VALIDATE_EMAIL), 409, 'Vincule o e-mail do comprador no painel web.');
        $url = route('digital-portal.login', ['organization' => $id]);

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store');
    }

    public function courtesy(Request $request, DigitalCatalogService $catalog): JsonResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'product' => ['required', 'integer'], 'buyer_name' => ['nullable', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'], 'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $grant = $catalog->grantCourtesy($id, $request->user()->id, $data['product'], $data['email'],
            $data['reason'], $data['expires_at'] ?? null, $data['buyer_name'] ?? null);

        return response()->json(['data' => $grant->only(['id', 'source'])], 201);
    }

    public function revoke(Request $request, int $grant): JsonResponse
    {
        $id = $this->organizationId($request);
        DigitalAccessGrant::where('organization_id', $id)->where('source', 'courtesy')
            ->findOrFail($grant)->update(['revoked_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
