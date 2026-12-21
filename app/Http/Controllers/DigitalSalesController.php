<?php

namespace App\Http\Controllers;

use App\Jobs\SendDigitalAccessEmail;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Models\Organization;
use App\Services\DigitalSales\DigitalBuyerLink;
use App\Services\DigitalSales\DigitalAsaasService;
use App\Services\DigitalSales\DigitalAutomationSettings;
use App\Services\DigitalSales\DigitalCatalogService;
use App\Services\DigitalSales\DigitalChatSaleService;
use App\Services\DigitalSales\DigitalPdfWatermark;
use App\Services\DigitalSales\DigitalPortalAccess;
use App\Services\Features\EntitlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
            'products' => DigitalProduct::where('organization_id', $id)->with('components')->orderBy('name')->get(),
            'orders' => DigitalOrder::where('organization_id', $id)->latest('id')->limit(100)->get(),
            'grants' => DigitalAccessGrant::where('organization_id', $id)->latest('id')->limit(100)->get(),
        ]);
    }

    public function assistedSale(Request $request, DigitalChatSaleService $sales): View
    {
        $id = $this->organizationId($request);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'conversation' => ['nullable', 'integer']]);
        $search = trim($data['q'] ?? '');
        $query = Conversation::where('organization_id', $id)->where('origin', 'whatsapp');
        if ($search !== '') {
            $query->whereHas('contact', fn ($contact) => $contact->where('organization_id', $id)
                ->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%')));
        }
        $chats = $query->latest('id')->limit(50)->get()->map(function ($chat) use ($sales, $request) {
            try {
                return $sales->authorize($request->user(), $chat->id);
            } catch (HttpExceptionInterface $exception) {
                if (in_array($exception->getStatusCode(), [403, 404, 409], true) === false) {
                    throw $exception;
                }

                return null;
            }
        })->filter();
        $selected = isset($data['conversation']) ? $sales->authorize($request->user(), $data['conversation']) : null;

        return view('digital-sales.assisted-sale', [
            'chats' => $chats,
            'selected' => $selected,
            'suggestions' => $selected ? $sales->buyerSuggestions($selected) : [],
            'products' => DigitalProduct::where('organization_id', $id)->where('is_active', true)->orderBy('name')->get(),
            'search' => $search,
            'attempt' => (string) Str::uuid(),
        ]);
    }

    public function releaseAssistedSale(Request $request, DigitalChatSaleService $sales): RedirectResponse
    {
        $this->organizationId($request);
        $data = $request->validate([
            'conversation' => ['required', 'integer'],
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_email' => ['required', 'email', 'max:255'],
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'integer', 'distinct'],
            'attempt' => ['required', 'uuid'],
            'confirmed' => ['accepted'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);
        $chat = $sales->authorize($request->user(), $data['conversation']);
        $order = $sales->sellConfirmed($request->user(), $chat, $data['products'], $data['attempt'],
            $data['reference'] ?? null, [
                'name' => trim($data['buyer_name']),
                'email' => mb_strtolower(trim($data['buyer_email'])),
            ]);

        return redirect()->route('digital-sales.index')->with('status', 'Pedido #'.$order->id.' confirmado. Envio de acesso solicitado.');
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
        $query->update(['is_active' => (bool) $record->is_active === false, 'updated_at' => now()]);

        return back()->with('status', 'Resposta atualizada.');
    }

    public function product(Request $request, DigitalCatalogService $catalog): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $this->productData($request);
        if (($data['kind'] ?? 'file') === 'bundle') {
            $catalog->createBundle($id, $data, $data['components']);
        } else {
            $request->validate(['pdf' => ['required', 'file', 'mimes:pdf',
                'max:'.max(1, (int) config('digital_sales.max_pdf_kilobytes'))]]);
            $catalog->createProduct($id, $data, $request->file('pdf'));
        }

        return back()->with('status', 'Produto cadastrado.');
    }

    private function productData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'kind' => ['sometimes', 'in:file,bundle'],
            'price' => ['required_without:price_cents', 'string', 'regex:/^\d{1,7}([.,]\d{1,2})?$/'],
            'price_cents' => ['required_without:price', 'integer', 'min:1', 'max:999999999'],
            'components' => ['required_if:kind,bundle', 'array', 'min:2', 'max:100'],
            'components.*' => ['integer', 'distinct'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['price'])) {
            $parts = explode('.', str_replace(',', '.', $data['price']));
            $data['price_cents'] = ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '', 2, '0');
        }
        if ($data['price_cents'] < 1) {
            throw ValidationException::withMessages(['price' => 'Informe um preço maior que zero.']);
        }

        return $data;
    }

    public function updateProduct(Request $request, int $product, DigitalCatalogService $catalog): RedirectResponse
    {
        $id = $this->organizationId($request);
        $item = DigitalProduct::where('organization_id', $id)->findOrFail($product);
        $request->merge(['kind' => $item->kind]);
        $data = $this->productData($request);
        $catalog->updateProduct($id, $product, $data, $item->isBundle() ? $data['components'] : null);

        return back()->with('status', 'Produto atualizado.');
    }

    public function updateKnowledge(Request $request, int $entry): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate(['question' => ['required', 'string', 'max:255'],
            'answer' => ['required', 'string', 'max:10000']]);
        $query = DB::table('digital_knowledge_entries')->where('organization_id', $id)->where('id', $entry);
        abort_unless($query->exists(), 404);
        $query->update($data + ['updated_at' => now()]);

        return back()->with('status', 'Resposta atualizada.');
    }

    public function toggle(Request $request, int $product): RedirectResponse
    {
        $id = $this->organizationId($request);
        $item = DigitalProduct::where('organization_id', $id)->findOrFail($product);
        $item->update(['is_active' => (bool) $item->is_active === false]);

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
            'buyer_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $catalog->grantCourtesy($id, $request->user()->id, $data['product'],
            $data['email'], $data['reason'], $data['expires_at'] ?? null, $data['buyer_name'] ?? null);

        return back()->with('status', 'Cortesia concedida.');
    }

    public function revoke(Request $request, int $grant): RedirectResponse
    {
        $id = $this->organizationId($request);
        DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant)
            ->update(['revoked_at' => now()]);

        return back()->with('status', 'Acesso revogado.');
    }

    public function bindEmail(Request $request, int $order): RedirectResponse
    {
        $id = $this->organizationId($request);
        $data = $request->validate([
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_email' => ['required', 'email', 'max:255'],
            'confirmed' => ['accepted'],
        ]);
        DB::transaction(function () use ($id, $order, $data, $request) {
            $sale = DigitalOrder::where('organization_id', $id)->lockForUpdate()->findOrFail($order);
            abort_unless(in_array($sale->status, ['pending', 'paid'], true) && empty($sale->buyer_email), 409);
            $email = mb_strtolower(trim($data['buyer_email']));
            $sale->update(['buyer_email' => $email, 'buyer_name' => trim($data['buyer_name'])]);
            DigitalAccessGrant::where('organization_id', $id)->where('digital_order_id', $sale->id)
                ->whereNull('buyer_email')->update(['buyer_email' => $email]);
            if ($sale->status === 'paid') {
                SendDigitalAccessEmail::dispatch($sale->id)->afterCommit();
            }
            Log::info('Digital order email bound', [
                'organization_id' => $id, 'order_id' => $sale->id, 'user_id' => $request->user()->id,
            ]);
        });

        return back()->with('status', 'Nome e e-mail vinculados ao pedido.');
    }

    public function link(Request $request, int $grant): RedirectResponse
    {
        $id = $this->organizationId($request);
        $access = DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant);
        abort_unless($access->isUsable(), 410);
        abort_unless(filter_var($access->buyer_email, FILTER_VALIDATE_EMAIL), 409, 'Vincule o e-mail do comprador ao pedido.');
        $url = app(DigitalBuyerLink::class)->issue($access);

        return back()->with('download_link', $url);
    }

    public function revokeBuyerLinks(Request $request, int $grant): RedirectResponse
    {
        $id = $this->organizationId($request);
        $access = DigitalAccessGrant::where('organization_id', $id)->findOrFail($grant);
        app(DigitalBuyerLink::class)->revokeForGrant($access);

        return back()->with('status', 'Links deste acesso foram revogados. A compra continua ativa.');
    }

    public function download(Request $request, string $grant, DigitalPortalAccess $portal, DigitalPdfWatermark $watermark)
    {
        $access = DigitalAccessGrant::where('public_id', $grant)->firstOrFail();
        if ($portal->hasSession($request) === false) {
            return redirect()->route('digital-portal.login', ['organization' => $access->organization_id])
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $portal->authorize($request, $access);
        $product = DigitalProduct::where('organization_id', $access->organization_id)->findOrFail($access->digital_product_id);
        if ($product->isBundle()) {
            $files = $product->components()->where('digital_products.organization_id', $access->organization_id)
                ->where('digital_products.kind', 'file')->get()->map(fn ($file) => [
                    'name' => $file->name,
                    'url' => route('digital-sales.bundle-file', ['grant' => $grant, 'product' => $file->id]),
                ]);

            return response()->view('digital-sales.bundle-download', ['name' => $product->name, 'files' => $files])
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        return $watermark->download($access, $product);
    }

    public function bundleFile(Request $request, string $grant, int $product, DigitalPortalAccess $portal, DigitalPdfWatermark $watermark)
    {
        $access = DigitalAccessGrant::where('public_id', $grant)->firstOrFail();
        if ($portal->hasSession($request) === false) {
            return redirect()->route('digital-portal.login', ['organization' => $access->organization_id])
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $portal->authorize($request, $access);
        $bundle = DigitalProduct::where('organization_id', $access->organization_id)->findOrFail($access->digital_product_id);
        abort_unless($bundle->isBundle(), 404);
        $file = $bundle->components()->where('digital_products.organization_id', $access->organization_id)
            ->where('digital_products.kind', 'file')->where('digital_products.id', $product)->firstOrFail();

        return $watermark->download($access, $file);
    }
}
