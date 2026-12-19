<?php

namespace App\Services\DigitalSales;

use App\Jobs\SendDigitalChatAccess;
use App\Models\Conversation;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\User;
use App\Services\Features\EntitlementService;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Messaging\OutboundIntentService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final readonly class DigitalChatSaleService
{
    public function __construct(
        private ConversationPermissionService $permissions,
        private MessagingAccessPolicy $messaging,
        private DigitalCatalogService $catalog,
        private OutboundIntentService $outbound,
    ) {}

    public function authorize(User $user, int $conversationId): Conversation
    {
        $org = $user->organization;
        abort_unless($org && $org->is_active && $org->isCommerciallyAuthorized()
            && app(EntitlementService::class)->allows($org, 'digital_sales'), 403);
        $conversation = Conversation::where('organization_id', $user->organization_id)->findOrFail($conversationId);
        abort_unless($this->permissions->canReply($user, $conversation), 403);
        $instance = $conversation->whatsappInstance;
        $contact = $conversation->contact;
        abort_unless($conversation->origin !== 'internal_portal' && $instance && $contact
            && (int) $instance->organization_id === (int) $user->organization_id
            && (int) $contact->organization_id === (int) $user->organization_id
            && $instance->canSendOutboundMessages() && $this->messaging->allows($instance), 409, 'Canal ou contato WhatsApp indisponível.');

        return $conversation;
    }

    public function create(User $user, Conversation $conversation, array $products, string $key): DigitalOrder
    {
        $requestKey = hash('sha256', 'chat:'.$user->id.':'.$conversation->id.':'.$key);
        $fingerprint = hash('sha256', json_encode(array_values($products), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $conversation, $products, $requestKey, $fingerprint) {
            Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $existing = DigitalOrder::where('organization_id', $user->organization_id)
                ->where('integration_key', $requestKey)->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }
            $contact = $conversation->contact;
            $order = $this->catalog->createOrder((int) $user->organization_id, $user->id, [
                'name' => $contact->name ?: 'Contato WhatsApp',
                'email' => $contact->email ?? null,
                'phone' => $contact->phone,
            ], $products);
            $order->update([
                'conversation_id' => $conversation->id,
                'contact_id' => $contact->id,
                'integration_key' => $requestKey,
                'request_fingerprint' => $fingerprint,
            ]);

            return $order;
        });
    }

    public function confirm(User $user, Conversation $conversation, int $orderId, ?string $reference): DigitalOrder
    {
        return DB::transaction(function () use ($user, $conversation, $orderId, $reference) {
            $order = DigitalOrder::where('organization_id', $user->organization_id)
                ->where('conversation_id', $conversation->id)->where('contact_id', $conversation->contact_id)
                ->lockForUpdate()->findOrFail($orderId);
            if ($order->status === 'paid' && $order->payment_provider === 'manual') {
                return $order;
            }
            abort_unless($order->status === 'pending' && ! $order->payment_provider
                && ! $order->provider_payment_id && ! $order->payment_department_id, 409, 'Pedido já vinculado a uma cobrança.');
            $lines = ['Pagamento confirmado. Seus materiais digitais estão disponíveis.', ''];
            foreach ($order->items as $item) {
                $grant = DigitalAccessGrant::firstOrCreate([
                    'digital_order_id' => $order->id,
                    'digital_product_id' => $item->digital_product_id,
                ], [
                    'public_id' => (string) Str::uuid(),
                    'organization_id' => $order->organization_id,
                    'buyer_email' => $order->buyer_email,
                    'granted_by' => $user->id,
                    'source' => 'purchase',
                ]);
                $url = URL::temporarySignedRoute('digital-sales.download',
                    now()->addMinutes(max(1, (int) config('digital_sales.download_link_minutes'))),
                    ['grant' => $grant->public_id]);
                $lines[] = $item->product_name."\n".$url;
                $lines[] = '';
            }
            abort_if(count($order->items) === 0, 409);
            $lines[] = 'Os links são temporários. Se precisar de um novo link, fale com a nossa equipe.';
            $message = $this->outbound->createHumanText($conversation, $user, implode("\n", $lines), null, 'digital-sale:'.$order->public_id);
            $order->update([
                'status' => 'paid',
                'payment_provider' => 'manual',
                'paid_at' => now(),
                'payment_confirmed_by' => $user->id,
                'manual_payment_reference' => $reference,
                'access_message_id' => $message->id,
            ]);
            SendDigitalChatAccess::dispatch((int) $user->organization_id, $message->id)->afterCommit();

            return $order;
        });
    }
}
