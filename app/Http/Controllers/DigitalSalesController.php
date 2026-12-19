<?php

namespace App\Http\Controllers;

use App\Jobs\SendDigitalAccessEmail;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalAsaasService;
use App\Services\DigitalSales\DigitalAutomationSettings;
use App\Services\DigitalSales\DigitalCatalogService;
use App\Services\Features\EntitlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DigitalSalesController extends Controller
{
    private function organizationId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin() && $user->organization_id, 403);
        $organization = Organization::find($user->organization_id);
        abort_unless($organization && $organization->is_active
            && $organization->isCommerciallyAuthorized()
            && app(EntitlementService::class)->allows($organization, 'digital_sales'), 403);

        return (int) $organization->id;
    }

    public function index(Request $request): View
    {
        $id = $this->organizationId($request);

        return view('digital-sales.index', [
            'automationEnabled' => app(DigitalAutomationSettings::class)->enabled(Organization::findOrFail($id)),
            'knowledge' => DB::table('digital_knowledge_entries')
                ->where('organization_id', $id)->orderBy('id')->get(),
            'departments' => Department::where('organization_id', $id)->where('payment_enabled', true)
                ->where('payment_provider', 'asaas')->get()->filter(fn ($department) => $department->paymentProviderIsValidated()),
            'products' => DigitalProduct::where('organization_id', $id)->orderBy('name')->get(),
            'orders' => DigitalOrder::where('organization_id', $id)->latest('id')->limit(100)->get(),
            'grants' => DigitalAccessGrant::where('organization_id', $id)->latest('id')->limit(100)->get(),
        ]);
    }

    public function automation(Request $request, DigitalAutomationSettings $settings): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $settings->update($id, $request->user()->id, (bool) $data['enabled']);

        return back()->with('status', 'Configuração de atendimento automático atualizada.');
    }

    public function knowledge(Request $request): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate(['question' => ['required', 'string', 'max:255'],
            'answer' => ['required', 'string', 'max:10000']]);
        DB::table('digital_knowledge_entries')->insert([
            'organization_id' => $id, 'question' => $data['question'], 'answer' => $data['answer'],
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('status', 'Resposta cadastrada.');
    }

    public function toggleKnowledge(Request $request, int $entry): RedirectResponse
    {
        $id = $this->organizationId($request);
        $query = DB::table('digital_knowledge_entries')->where('organization_id', $id)->where('id', $entry);
        $record = $query->first();
        abort_unless($record, 404);
        $query->update(['is_active' => ! $record->is_active, 'updated_at' => now()]);

        return back()->with('status', 'Resposta atualizada.');
    }

    public function product(Request $request, DigitalCatalogService $catalog): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'price_cents' => ['required', 'integer', 'min:1', 'max:999999999'],
            'pdf' => ['required', 'file', 'mimes:pdf', 'max:'.max(1, (int) config('digital_sales.max_pdf_kilobytes'))],
        ]);
        $catalog->createProduct($id, $data, $request->file('pdf'));

        return back()->with('status', 'Produto cadastrado.');
    }

    public function toggle(Request $request, int $product): RedirectResponse
    {
        $id = $this->organizationId($request);
        $item = DigitalProduct::where('organization_id', $id)->findOrFail($product);
        $item->update(['is_active' => ! $item->is_active]);

        return back()->with('status', 'Disponibilidade atualizada.');
    }

    public function order(Request $request, DigitalCatalogService $catalog): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_email' => ['required', 'email', 'max:255'],
            'buyer_phone' => ['nullable', 'string', 'max:32'],
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'integer', 'distinct'],
        ]);
        $catalog->createOrder($id, $request->user()->id, [
            'name' => $data['buyer_name'],
            'email' => $data['buyer_email'],
            'phone' => $data['buyer_phone'] ?? null,
        ], $data['products']);

        return back()->with('status', 'Pedido criado como pendente de pagamento.');
    }

    public function charge(Request $request, int $order, DigitalAsaasService $asaas): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'department' => ['required', 'integer'],
            'document' => ['required', 'string', 'max:20', 'regex:/^[0-9.\/-]{11,20}$/'],
        ]);
        $digits = preg_replace('/\\D+/', '', $data['document']);
        abort_unless(in_array(strlen($digits), [11, 14], true), 422);
        $sale = DigitalOrder::where('organization_id', $id)->findOrFail($order);
        $department = Department::where('organization_id', $id)->findOrFail($data['department']);
        $asaas->createCharge($sale, $department, $digits);

        return back()->with('status', 'Cobrança disponível no pedido.');
    }

    public function resend(Request $request, int $order): RedirectResponse
    {
        $id = $this->organizationId($request);
        $sale = DigitalOrder::where('organization_id', $id)->findOrFail($order);
        abort_unless($sale->status === 'paid' && $sale->buyer_email, 409);
        // A new email can be requested after the previous signed links expire.
        DB::transaction(function () use ($sale) {
            $locked = DigitalOrder::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $locked->update(['access_email_sent_at' => null]);
            SendDigitalAccessEmail::dispatch($locked->id)->afterCommit();
        });

        return back()->with('status', 'Reenvio de acesso solicitado.');
    }

    public function courtesy(Request $request, DigitalCatalogService $catalog): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'product' => ['required', 'integer'],
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $catalog->grantCourtesy($id, $request->user()->id, $data['product'],
            $data['email'], $data['reason'], $data['expires_at'] ?? null);

        return back()->with('status', 'Cortesia concedida.');
    }

    public function revoke(Request $request, int $grant): RedirectResponse
    {
        $id = $this->organizationId($request);
        DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant)
            ->update(['revoked_at' => now()]);

        return back()->with('status', 'Acesso revogado.');
    }

    public function link(Request $request, int $grant): RedirectResponse
    {
        $id = $this->organizationId($request);
        $access = DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant);
        abort_unless($access->isUsable(), 410);
        $url = URL::temporarySignedRoute('digital-sales.download',
            now()->addMinutes(max(1, (int) config('digital_sales.download_link_minutes'))),
            ['grant' => $access->public_id]);

        return back()->with('download_link', $url);
    }

    public function download(string $grant): StreamedResponse
    {
        $access = DigitalAccessGrant::where('public_id', $grant)->firstOrFail();
        abort_unless($access->isUsable(), 410);
        $product = DigitalProduct::where('organization_id', $access->organization_id)
            ->findOrFail($access->digital_product_id);
        $stream = Storage::disk($product->storage_disk)->readStream($product->storage_path);
        abort_unless(is_resource($stream), 404);

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 'apostila-'.$product->id.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
