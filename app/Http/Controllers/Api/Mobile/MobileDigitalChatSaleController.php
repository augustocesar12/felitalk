<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ConversationMessage;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Models\DomainEvent;
use App\Services\DigitalSales\DigitalAutomationSettings;
use App\Services\DigitalSales\DigitalChatSaleService;
use App\Services\Features\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileDigitalChatSaleController extends Controller
{
    public function index(Request $request, int $conversation, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $orders = DigitalOrder::where('organization_id', $chat->organization_id)
            ->where('conversation_id', $chat->id)->where('contact_id', $chat->contact_id)
            ->latest('id')->limit(20)->get(['id', 'status', 'total_cents', 'access_message_id']);
        $messages = ConversationMessage::where('organization_id', $chat->organization_id)
            ->whereIn('id', $orders->pluck('access_message_id')->filter())
            ->get(['id', 'status', 'send_attempts', 'payload'])->keyBy('id');
        $keys = $messages->map(fn ($message) => $chat->organization_id.':send:'.$message->id.':'.($message->payload['retry_count'] ?? 0));
        $events = DomainEvent::where('organization_id', $chat->organization_id)
            ->whereIn('deduplication_key', $keys)->pluck('status', 'deduplication_key');

        return response()->json([
            'contact' => $chat->contact->name,
            'products' => DigitalProduct::where('organization_id', $chat->organization_id)
                ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price_cents']),
            'orders' => $orders->map(fn ($order) => [
                'id' => $order->id, 'status' => $order->status, 'total_cents' => $order->total_cents,
                'message_status' => $messages->get($order->access_message_id)?->status,
                'can_reissue' => $order->status === 'paid' && in_array($messages->get($order->access_message_id)?->status, ['sent', 'delivered', 'read'], true),
                'event_status' => $events->get($keys->get($order->access_message_id)),
                'can_request_send' => $order->status === 'paid'
                    && $messages->get($order->access_message_id)?->status === 'pending'
                    && (int) $messages->get($order->access_message_id)?->send_attempts === 0
                    && ! $events->has($keys->get($order->access_message_id)),
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, int $conversation, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $data = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:10'],
            'products.*' => ['required', 'integer', 'distinct'],
            'request_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/D'],
        ]);
        $order = $sales->create($request->user(), $chat, $data['products'], $data['request_key']);

        return response()->json(['data' => $order->only(['id', 'status', 'total_cents'])], 201);
    }

    public function reissue(Request $request, int $conversation, int $order, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $data = $request->validate([
            'request_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/D'],
        ]);
        $message = $sales->reissue($request->user(), $chat, $order, $data['request_key']);

        return response()->json(['message_id' => $message->id, 'status' => $message->status]);
    }

    public function recover(Request $request, int $conversation, int $order, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $sales->requestMissingDelivery($request->user(), $chat, $order);

        return response()->json(['requested' => true]);
    }

    public function sell(Request $request, int $conversation, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $data = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:10'],
            'products.*' => ['required', 'integer', 'distinct'],
            'request_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/D'],
            'confirmed' => ['required', 'accepted'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);
        $order = $sales->sellConfirmed($request->user(), $chat, $data['products'],
            $data['request_key'], $data['reference'] ?? null);

        return response()->json(['data' => $order->only(['id', 'status', 'total_cents', 'access_message_id'])], 201);
    }

    public function confirm(Request $request, int $conversation, int $order, DigitalChatSaleService $sales): JsonResponse
    {
        $chat = $sales->authorize($request->user(), $conversation);
        $data = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);
        $sale = $sales->confirm($request->user(), $chat, $order, $data['reference'] ?? null);

        return response()->json(['data' => $sale->only(['id', 'status', 'access_message_id'])]);
    }

    public function automation(Request $request, DigitalAutomationSettings $settings): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin() && $user->organization
            && app(EntitlementService::class)->allows($user->organization, 'digital_sales'), 403);
        if ($request->isMethod('post')) {
            $data = $request->validate(['enabled' => ['required', 'boolean']]);
            $settings->update((int) $user->organization_id, $user->id, (bool) $data['enabled']);
            $user->load('organization');
        }

        return response()->json(['enabled' => $settings->enabled($user->organization)]);
    }
}
