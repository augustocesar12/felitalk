<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Services\DigitalSales\DigitalAsaasService;
use App\Services\DigitalSales\DigitalAutomationSettings;
use App\Services\DigitalSales\DigitalCatalogService;
use App\Services\Features\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DigitalIntegrationController extends Controller
{
    private function client(Request $request, string $permission)
    {
        $client = $request->attributes->get('integration_application');
        abort_unless($client && in_array($permission, $client->permissions ?? [], true)
            && app(EntitlementService::class)->allows($client->organization, 'digital_sales'), 403);

        abort_unless(app(DigitalAutomationSettings::class)->enabled($client->organization), 403, 'Automação de vendas digitais desativada.');

        return $client;
    }

    public function state(Request $request): JsonResponse
    {
        $client = $request->attributes->get('integration_application');
        abort_unless($client && in_array('read', $client->permissions ?? [], true)
            && app(EntitlementService::class)->allows($client->organization, 'digital_sales'), 403);

        return response()->json(['enabled' => app(DigitalAutomationSettings::class)->enabled($client->organization)]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $client = $this->client($request, 'read');

        return response()->json(['data' => DigitalProduct::where('organization_id', $client->organization_id)
            ->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'description', 'price_cents'])]);
    }

    public function knowledge(Request $request): JsonResponse
    {
        $client = $this->client($request, 'read');

        return response()->json(['data' => DB::table('digital_knowledge_entries')
            ->where('organization_id', $client->organization_id)->where('is_active', true)
            ->orderBy('id')->limit(200)->get(['id', 'question', 'answer'])]);
    }

    public function order(Request $request, DigitalCatalogService $catalog): JsonResponse
    {
        $client = $this->client($request, 'digital:write');
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $key), 422);
        $data = $request->validate([
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_email' => ['required', 'email', 'max:255'],
            'buyer_phone' => ['nullable', 'string', 'max:32'],
            'conversation_id' => ['nullable', 'integer'],
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'integer', 'distinct'],
        ]);
        if (! empty($data['conversation_id'])) {
            abort_unless(Conversation::where('organization_id', $client->organization_id)
                ->whereKey($data['conversation_id'])->exists(), 404);
        }
        $requestKey = hash('sha256', $client->id.':'.$key);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $order = DB::transaction(function () use ($client, $data, $catalog, $requestKey, $fingerprint) {
            $client->newQuery()->whereKey($client->id)->lockForUpdate()->firstOrFail();
            $existing = DigitalOrder::where('organization_id', $client->organization_id)
                ->where('integration_key', $requestKey)->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }
            $order = $catalog->createOrder((int) $client->organization_id, null, [
                'name' => $data['buyer_name'], 'email' => $data['buyer_email'], 'phone' => $data['buyer_phone'] ?? null,
            ], $data['products']);
            $order->update(['integration_key' => $requestKey, 'request_fingerprint' => $fingerprint,
                'conversation_id' => $data['conversation_id'] ?? null]);

            return $order;
        });

        return response()->json($order->only(['public_id', 'status', 'total_cents', 'payment_url']));
    }

    public function charge(Request $request, string $order, DigitalAsaasService $asaas): JsonResponse
    {
        $client = $this->client($request, 'digital:write');
        $data = $request->validate([
            'department_id' => ['required', 'integer'],
            'document' => ['required', 'string', 'regex:/^[0-9.\/-]{11,20}$/'],
        ]);
        $document = preg_replace('/\D+/', '', $data['document']);
        abort_unless(in_array(strlen($document), [11, 14], true), 422);
        $sale = DigitalOrder::where('organization_id', $client->organization_id)->where('public_id', $order)->firstOrFail();
        $department = Department::where('organization_id', $client->organization_id)->findOrFail($data['department_id']);
        $sale = $asaas->createCharge($sale, $department, $document);

        return response()->json($sale->only(['public_id', 'status', 'total_cents', 'payment_url']));
    }
}
