<?php

namespace App\Services\DigitalSales;

use App\Jobs\SendDigitalChatAccess;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DomainEvent;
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

    /**
     * Suggestions are unverified: only the seller can confirm the order's email.
     */
    public function buyerSuggestions(Conversation $conversation): array
    {
        $contact = $conversation->contact;
        $emails = [];
        if (filter_var($contact->email, FILTER_VALIDATE_EMAIL)) {
            $emails[] = mb_strtolower(trim($contact->email));
        }

        $messages = ConversationMessage::where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)->where('direction', 'inbound')
            ->whereNull('deleted_at')->where('message_type', 'text')->latest('id')->limit(60)->pluck('body');
        foreach ($messages as $body) {
            preg_match_all('/[A-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', (string) $body, $matches);
            foreach ($matches[0] as $email) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = mb_strtolower($email);
                }
            }
        }

        $emails = array_values(array_unique($emails));

        return [
            'name' => $contact->name,
            'phone' => $contact->phone,
            'emails' => $emails,
            'email' => count($emails) === 1 ? $emails[0] : null,
        ];
    }

    public function create(User $user, Conversation $conversation, array $products, string $key, ?array $buyer = null): DigitalOrder
    {
        $requestKey = hash('sha256', 'chat:'.$user->id.':'.$conversation->id.':'.$key);
        $fingerprint = hash('sha256', json_encode($buyer === null ? array_values($products) : [array_values($products), $buyer], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $conversation, $products, $requestKey, $fingerprint, $buyer) {
            Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $existing = DigitalOrder::where('organization_id', $user->organization_id)
                ->where('integration_key', $requestKey)->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }
            $contact = $conversation->contact;
            $order = $this->catalog->createOrder((int) $user->organization_id, $user->id, [
                'name' => $buyer['name'] ?? ($contact->name ?: 'Contato WhatsApp'),
                'email' => $buyer['email'] ?? $contact->email ?? null,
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

    public function sellConfirmed(User $user, Conversation $conversation, array $products, string $key, ?string $reference, ?array $buyer = null): DigitalOrder
    {
        return DB::transaction(function () use ($user, $conversation, $products, $key, $reference, $buyer) {
            $order = $this->create($user, $conversation, $products, $key, $buyer);

            return $this->confirm($user, $conversation, $order->id, $reference);
        });
    }

    public function reissue(User $user, Conversation $conversation, int $orderId, string $requestKey): ConversationMessage
    {
        return DB::transaction(function () use ($user, $conversation, $orderId, $requestKey) {
            $order = DigitalOrder::where('organization_id', $user->organization_id)
                ->where('conversation_id', $conversation->id)->where('contact_id', $conversation->contact_id)
                ->where('status', 'paid')->lockForUpdate()->findOrFail($orderId);
            $key = 'digital-reissue:'.$order->public_id.':'.$requestKey;
            $existing = ConversationMessage::where('organization_id', $user->organization_id)
                ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
                ->where('conversation_id', $conversation->id)
                ->where('idempotency_key', 'application:'.hash('sha256', $key))->first();
            if ($existing) {
                return $existing;
            }
            $previous = ConversationMessage::where('organization_id', $user->organization_id)
                ->where('conversation_id', $conversation->id)->find($order->access_message_id);
            abort_unless($previous && in_array($previous->status, ['sent', 'delivered', 'read'], true), 409,
                'O envio anterior ainda precisa ser concluído ou analisado.');
            $grants = DigitalAccessGrant::where('organization_id', $user->organization_id)
                ->where('digital_order_id', $order->id)->lockForUpdate()->get()->keyBy('digital_product_id');
            $items = $order->items()->get();
            abort_if($items->isEmpty(), 409, 'Pedido sem produtos.');
            $lines = ['Segue um novo acesso aos seus materiais digitais.', ''];
            foreach ($items as $item) {
                $grant = $grants->get($item->digital_product_id);
                abort_unless($grant && $grant->isUsable(), 410, 'Acesso expirado ou revogado.');
                $url = URL::temporarySignedRoute('digital-sales.download',
                    now()->addMinutes(max(1, (int) config('digital_sales.download_link_minutes'))),
                    ['grant' => $grant->public_id]);
                $lines[] = $item->product_name."\n".$url;
                $lines[] = '';
            }
            $message = $this->outbound->createHumanText($conversation, $user, implode("\n", $lines), null, $key);
            $order->update(['access_message_id' => $message->id]);
            if (config('event_engine.enabled')) {
                $this->outbound->request($message);
            } else {
                SendDigitalChatAccess::dispatch((int) $user->organization_id, $message->id)->afterCommit();
            }

            return $message;
        });
    }

    public function requestMissingDelivery(User $user, Conversation $conversation, int $orderId): void
    {
        DB::transaction(function () use ($user, $conversation, $orderId) {
            $order = DigitalOrder::where('organization_id', $user->organization_id)
                ->where('conversation_id', $conversation->id)->where('contact_id', $conversation->contact_id)
                ->where('status', 'paid')->where('payment_provider', 'manual')
                ->lockForUpdate()->findOrFail($orderId);
            $message = ConversationMessage::where('organization_id', $user->organization_id)
                ->where('conversation_id', $conversation->id)->lockForUpdate()->findOrFail($order->access_message_id);
            $key = $user->organization_id.':send:'.$message->id.':'.($message->payload['retry_count'] ?? 0);
            abort_unless($message->status === 'pending' && (int) $message->send_attempts === 0
                && ! DomainEvent::where('organization_id', $user->organization_id)
                    ->where('deduplication_key', $key)->exists(), 409,
                'O envio já foi solicitado ou exige análise da equipe.');
            if (config('event_engine.enabled')) {
                $this->outbound->request($message);
            } else {
                SendDigitalChatAccess::dispatch((int) $user->organization_id, $message->id)->afterCommit();
            }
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
                if ($order->buyer_email) {
                    $lines[] = $item->product_name;

                    continue;
                }
                $url = URL::temporarySignedRoute('digital-sales.download',
                    now()->addMinutes(max(1, (int) config('digital_sales.download_link_minutes'))),
                    ['grant' => $grant->public_id]);
                $lines[] = $item->product_name."\n".$url;
                $lines[] = '';
            }
            abort_if(count($order->items) === 0, 409);
            if ($order->buyer_email) {
                $lines[] = 'Acesse seus materiais com o e-mail informado na compra:';
                $lines[] = route('digital-portal.login', ['organization' => $order->organization_id]);
            } else {
                $lines[] = 'Os links são temporários. Se precisar de um novo link, fale com a nossa equipe.';
            }
            $message = $this->outbound->createHumanText($conversation, $user, implode("\n", $lines), null, 'digital-sale:'.$order->public_id);
            $order->update([
                'status' => 'paid',
                'payment_provider' => 'manual',
                'paid_at' => now(),
                'payment_confirmed_by' => $user->id,
                'manual_payment_reference' => $reference,
                'access_message_id' => $message->id,
            ]);
            if (config('event_engine.enabled')) {
                // Persist the send event with the order and grant. The event engine
                // dispatches it after commit and can recover a missed queue dispatch.
                $this->outbound->request($message);
            } else {
                SendDigitalChatAccess::dispatch((int) $user->organization_id, $message->id)->afterCommit();
            }

            return $order;
        });
    }
}
