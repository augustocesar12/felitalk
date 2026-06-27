<?php

namespace App\Services\Payments;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Support\BrazilianMoney;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use Illuminate\Support\Str;
use Throwable;

class SalesMenuService
{
    public function __construct(
        private readonly MessageService $messageService,
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
    ) {
    }

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        if (! $this->isAwaitingMenuChoice($conversation)) {
            return false;
        }

        $choice = trim((string) ($inboundMessage->body ?? ''));

        if (in_array(Str::lower(Str::ascii($choice)), ['1', 'ver produtos', 'produtos'], true)) {
            $metadata = $conversation->metadata ?? [];
            $metadata = $this->clearMenuMetadata($metadata);
            $metadata['sales_menu_handoff_to_human'] = true;
            $metadata['sales_menu_completed_at'] = now()->toISOString();

            $conversation->forceFill([
                'metadata' => $metadata,
            ])->save();

            $this->sendText(
                $conversation,
                $this->buildProductCatalogMessage($conversation->currentDepartment),
                'sales_menu.products_catalog',
                $inboundMessage
            );

            return true;
        }

        if (in_array(Str::lower(Str::ascii($choice)), ['2', 'falar com atendente', 'atendente'], true)) {
            $metadata = $conversation->metadata ?? [];
            $metadata = $this->clearMenuMetadata($metadata);
            $metadata['sales_menu_handoff_to_human'] = true;
            $metadata['sales_menu_completed_at'] = now()->toISOString();

            $conversation->forceFill([
                'metadata' => $metadata,
            ])->save();

            $this->sendText(
                $conversation,
                'Perfeito. Um atendente ira recebe-lo em breve.',
                'sales_menu.handoff_to_human',
                $inboundMessage
            );

            return true;
        }

        if (in_array(Str::lower(Str::ascii($choice)), ['3', 'ver status do pedido', 'status', 'pedido'], true)) {
            $this->sendText(
                $conversation,
                $this->buildOrderStatusMessage($conversation),
                'sales_menu.order_status',
                $inboundMessage
            );

            $this->promptMenuIfEligible($conversation, $inboundMessage, true);

            return true;
        }

        $this->sendText(
            $conversation,
            "Opcao invalida.\n\n" . $this->buildMenuMessage($conversation->currentDepartment),
            'sales_menu.invalid_choice',
            $inboundMessage
        );

        return true;
    }

    public function promptMenuIfEligible(Conversation $conversation, ?ConversationMessage $triggerMessage = null, bool $force = false): bool
    {
        $conversation->loadMissing(['currentDepartment.paymentProducts', 'contact', 'whatsappInstance']);
        $department = $conversation->currentDepartment;

        if (! $department || ! $this->departmentSupportsMenu($department, $conversation)) {
            return false;
        }

        if (! $force && ! $this->shouldAutoPrompt($conversation)) {
            return false;
        }

        $metadata = $conversation->metadata ?? [];
        $metadata = $this->clearMenuMetadata($metadata);
        $metadata['awaiting_sales_menu_choice'] = true;
        $metadata['sales_menu_prompted_at'] = now()->toISOString();
        unset($metadata['sales_menu_handoff_to_human']);

        $conversation->forceFill([
            'metadata' => $metadata,
        ])->save();

        $body = $this->buildMenuMessage($department);
        $this->sendText($conversation, $body, 'sales_menu.prompted', $triggerMessage);

        return true;
    }

    /**
     * @return array{
     *   department_exists:bool,
     *   payment_enabled:bool,
     *   payment_provider:?string,
     *   provider_validated:bool,
     *   active_product_count:int
     * }
     */
    public function menuEligibilitySnapshot(?Department $department): array
    {
        return [
            'department_exists' => $department !== null,
            'payment_enabled' => (bool) ($department?->payment_enabled ?? false),
            'payment_provider' => $department?->payment_provider,
            'provider_validated' => (bool) ($department?->paymentProviderIsValidated() ?? false),
            'active_product_count' => $department?->paymentProducts()->where('is_active', true)->count() ?? 0,
        ];
    }

    public function clearMenuState(Conversation $conversation): void
    {
        $conversation->forceFill([
            'metadata' => $this->clearMenuMetadata($conversation->metadata ?? []),
        ])->save();
    }

    public function departmentSupportsMenu(Department $department, ?Conversation $conversation = null): bool
    {
        return (bool) $department->payment_enabled
            && filled($department->payment_provider)
            && $department->paymentMethodEnabled('pix')
            && $department->paymentProviderIsValidated()
            && ($conversation === null || $department->paymentFlowAvailableForConversation($conversation))
            && $department->paymentProducts()->where('is_active', true)->exists();
    }

    private function shouldAutoPrompt(Conversation $conversation): bool
    {
        $metadata = $conversation->metadata ?? [];

        if (($metadata['service_audience'] ?? 'external') === 'internal') {
            return false;
        }

        if ((bool) ($metadata['sales_menu_handoff_to_human'] ?? false)) {
            return false;
        }

        if ((bool) ($metadata['awaiting_department_selection'] ?? false)) {
            return false;
        }

        if ((bool) ($metadata['payment_flow_active'] ?? false)) {
            return false;
        }

        return ! (bool) ($metadata['awaiting_sales_menu_choice'] ?? false);
    }

    private function isAwaitingMenuChoice(Conversation $conversation): bool
    {
        return (bool) (($conversation->metadata ?? [])['awaiting_sales_menu_choice'] ?? false);
    }

    private function clearMenuMetadata(array $metadata): array
    {
        unset(
            $metadata['awaiting_sales_menu_choice'],
            $metadata['sales_menu_prompted_at']
        );

        return $metadata;
    }

    private function buildMenuMessage(?Department $department): string
    {
        $products = $department?->paymentProducts()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get() ?? collect();
        $lines = [];

        if (filled($department?->paymentInitialMessage())) {
            $lines[] = trim((string) $department->paymentInitialMessage());
            $lines[] = '';
        }

        $lines[] = 'Ola! Escolha uma opcao:';
        $lines[] = '';
        $lines[] = '1. Ver produtos';
        $lines[] = '2. Falar com atendente';
        $lines[] = '3. Ver status do pedido';

        if ($products->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Produtos em destaque:';

            foreach ($products->take(5) as $product) {
                $lines[] = '- ' . $product->name . ' - ' . BrazilianMoney::format($product->amount);
            }
        }

        $lines[] = '';
        $lines[] = 'Responda com o numero da opcao desejada.';

        return implode("\n", $lines);
    }

    private function buildOrderStatusMessage(Conversation $conversation): string
    {
        $payment = ConversationPayment::query()
            ->where('conversation_id', $conversation->id)
            ->orWhere(function ($query) use ($conversation) {
                if ($conversation->contact_id) {
                    $query->where('contact_id', $conversation->contact_id);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->latest('id')
            ->first();

        if (! $payment) {
            return 'Nao encontrei pedido registrado para este numero ate o momento.';
        }

        $lines = [
            'Status do seu pedido:',
            '',
            'Pedido: ' . ($payment->product_name ?: $payment->description ?: 'Pedido sem descricao'),
            'Valor: ' . $payment->formattedAmount(),
            'Status: ' . ConversationPayment::statusLabel($payment->status),
            'Criado em: ' . $payment->created_at?->format('d/m/Y H:i'),
        ];

        if ($payment->paid_at) {
            $lines[] = 'Confirmado em: ' . $payment->paid_at->format('d/m/Y H:i');
        }

        if ($payment->status === 'pending' && filled($payment->pix_copy_paste)) {
            $lines[] = '';
            $lines[] = 'Se precisar, podemos reenviar o PIX nesta conversa.';
        }

        return implode("\n", $lines);
    }

    private function buildProductCatalogMessage(?Department $department): string
    {
        $products = $department?->paymentProducts()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get() ?? collect();

        $lines = [
            'Produtos disponiveis:',
            '',
        ];

        foreach ($products as $index => $product) {
            $line = sprintf('%d. %s - %s', $index + 1, $product->name, BrazilianMoney::format((int) $product->amount));

            if (filled($product->description)) {
                $line .= ' | ' . trim((string) $product->description);
            }

            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = 'Se quiser seguir com a compra, um atendente ira continuar o atendimento e gerar o PIX por aqui.';

        return implode("\n", $lines);
    }

    private function sendText(
        Conversation $conversation,
        string $body,
        string $eventType,
        ?ConversationMessage $triggerMessage = null
    ): void {
        $message = $this->messageService->createSystemOutboundMessage($conversation, $body, [
            'source' => 'sales_menu',
            'event_type' => $eventType,
            'trigger_message_id' => $triggerMessage?->id,
        ]);

        try {
            $response = $conversation->whatsappInstance?->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText(
                    $conversation->whatsappInstance,
                    (string) ($conversation->contact?->phone ?? $triggerMessage?->contact_phone),
                    $body
                )
                : $this->evolutionGoService->sendText(
                    $conversation->whatsappInstance,
                    (string) ($conversation->contact?->phone ?? $triggerMessage?->contact_phone),
                    $body
                );

            if (! ($response['ok'] ?? false)) {
                $this->messageService->markAsFailed($message, $response);

                return;
            }

            $this->messageService->markAsSent($message, $response);
        } catch (Throwable $exception) {
            $this->messageService->markAsFailed($message, [
                'message' => 'Falha inesperada ao enviar menu comercial.',
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
