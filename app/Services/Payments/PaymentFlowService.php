<?php

namespace App\Services\Payments;

use App\Exceptions\StorageQuotaExceededException;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\DepartmentPaymentProduct;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\User;
use App\Services\Events\EventCartService;
use App\Services\Events\EventPaymentLifecycleService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Support\BrazilianMoney;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PaymentFlowService
{
    private const FLOW_FLAG = 'payment_flow_active';

    private const RECOVERY_FLAG = 'payment_recovery_active';

    private const POST_PAYMENT_FLAG = 'post_payment_purchase_active';

    private const EXISTING_PAYMENT_FLAG = 'existing_payment_action_active';

    private const CANCELED_PURCHASE_FLAG = 'canceled_purchase_action_active';

    private const INTERNAL_MEDIA_RECOVERABLE_STATUSES = ['quota_blocked', 'storage_failed', 'provider_failed'];

    public function __construct(
        private readonly MessageService $messageService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly AbacatePayService $abacatePayService,
        private readonly AsaasService $asaasService,
        private readonly PagBankService $pagBankService,
        private readonly EventPaymentLifecycleService $eventPaymentLifecycle,
        private readonly EventCartService $eventCartService,
    ) {}

    public function startFlow(Conversation $conversation, ?User $actor, bool $forceRestart = false): string
    {
        $conversation->loadMissing(['contact', 'currentDepartment.paymentProducts']);
        $department = $conversation->currentDepartment;

        if (! $department || ! $department->payment_enabled || blank($department->payment_provider)) {
            throw new RuntimeException('O departamento atual nao possui cobranca habilitada.');
        }

        if (! $department->hasAnyPaymentMethodEnabled()) {
            throw new RuntimeException('O departamento atual não possui uma forma de pagamento habilitada.');
        }

        if (! $department->paymentFlowAvailableForConversation($conversation)) {
            throw new RuntimeException('A cobranca deste departamento esta disponivel apenas para atendimentos iniciados apos a habilitacao.');
        }

        if (! $department->paymentProviderIsValidated()) {
            throw new RuntimeException('Valide a comunicacao com o provider de pagamento antes de usar /cobrar.');
        }

        if ($this->isFlowActive($conversation) && ! $forceRestart) {
            throw new RuntimeException('Ja existe uma cobranca em andamento nesta conversa.');
        }

        if ($forceRestart && $this->isFlowActive($conversation)) {
            $conversation->forceFill([
                'metadata' => $this->clearFlowMetadata($conversation->metadata ?? []),
            ])->save();

            $conversation->refresh();
        }

        $phone = trim((string) ($conversation->contact?->phone ?? ''));

        if ($phone === '') {
            throw new RuntimeException('Este atendimento nao possui telefone valido para cobranca.');
        }

        $products = $department->paymentProducts
            ->where('is_active', true)
            ->values();
        $savedCustomer = $this->extractSavedCustomerData($conversation->contact);

        $metadata = $conversation->metadata ?? [];
        $metadata[self::FLOW_FLAG] = true;
        $metadata['payment_flow_step'] = $products->isNotEmpty()
            ? 'product_selection'
            : ($savedCustomer ? 'existing_contact_confirmation' : 'payer_name');
        $metadata['payment_flow_started_by_user_id'] = $actor?->id;
        $metadata['payment_flow_started_at'] = now()->toISOString();
        $metadata['payment_flow_department_id'] = $department->id;
        $metadata['payment_flow_data'] = [
            'phone' => $this->normalizePhoneForPayment($phone) ?? $phone,
            'cart_items' => [],
            'saved_customer' => $savedCustomer,
        ];

        $conversation->forceFill([
            'metadata' => $metadata,
        ])->save();

        $message = $products->isNotEmpty()
            ? "Vamos montar sua cobrança.\n\n".$this->buildProductSelectionMessage($department)
            : ($savedCustomer
                ? $this->buildExistingContactMessage($savedCustomer)
                : 'Vamos gerar sua cobrança.'."\n\n".'Informe o nome completo do solicitante.');

        $this->sendTextToCustomer(
            $conversation,
            $message,
            $products->isNotEmpty()
                ? 'payment.flow.product_selection'
                : ($savedCustomer ? 'payment.flow.existing_contact_confirmation' : 'payment.flow.started')
        );

        return $forceRestart
            ? 'Fluxo de cobranca reiniciado com sucesso.'
            : 'Fluxo de cobranca iniciado com sucesso.';
    }

    public function cancelFlow(Conversation $conversation): string
    {
        if (! $this->isFlowActive($conversation)) {
            throw new RuntimeException('Nao ha cobranca em andamento nesta conversa.');
        }

        $eventCartId = (int) ($this->flowData($conversation)['event_cart_id'] ?? 0);
        if ($eventCartId > 0 && ($eventCart = EventCart::query()->find($eventCartId))) {
            $this->eventCartService->cancel($eventCart, 'payment_flow_canceled');
        }

        $this->promptAfterPurchaseCancellation($conversation, 'Fluxo de cobranca cancelado. As reservas foram liberadas.');

        return 'Fluxo de cobranca cancelado.';
    }

    public function handleIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage): bool
    {
        if (($conversation->metadata ?? [])[self::CANCELED_PURCHASE_FLAG] ?? false) {
            return $this->handleCanceledPurchaseChoice($conversation, $inboundMessage);
        }

        if (($conversation->metadata ?? [])[self::EXISTING_PAYMENT_FLAG] ?? false) {
            return $this->handleExistingPaymentChoice($conversation, $inboundMessage);
        }

        if (($conversation->metadata ?? [])[self::POST_PAYMENT_FLAG] ?? false) {
            return $this->handlePostPaymentChoice($conversation, $inboundMessage);
        }

        if (($conversation->metadata ?? [])[self::RECOVERY_FLAG] ?? false) {
            return $this->handlePaymentRecoveryChoice($conversation, $inboundMessage);
        }

        if (! $this->isFlowActive($conversation)) {
            return false;
        }

        $step = (string) (($conversation->metadata ?? [])['payment_flow_step'] ?? '');
        $body = trim((string) ($inboundMessage->body ?? ''));

        if ($body === '') {
            $this->sendTextToCustomer(
                $conversation,
                'Preciso dessa informacao para continuar a cobranca. Envie a resposta da etapa atual.',
                'payment.flow.empty_reply'
            );

            return true;
        }

        if (in_array(Str::lower(Str::ascii($body)), ['cancelar', 'cancela'], true)) {
            $eventCartId = (int) ($this->flowData($conversation)['event_cart_id'] ?? 0);
            if ($eventCartId > 0 && ($eventCart = EventCart::query()->find($eventCartId))) {
                $this->eventCartService->cancel($eventCart, 'customer_canceled_payment_flow');
            }
            $this->promptAfterPurchaseCancellation($conversation, 'Fluxo de cobranca cancelado. As reservas foram liberadas.');

            return true;
        }

        return match ($step) {
            'product_selection' => $this->storeProductSelection($conversation, $body),
            'product_quantity' => $this->storeProductQuantity($conversation, $body),
            'cart_action' => $this->handleCartAction($conversation, $body),
            'existing_contact_confirmation' => $this->handleExistingContactConfirmation($conversation, $body),
            'payer_name' => $this->storePayerName($conversation, $body),
            'related_to_student' => $this->storeRelatedToStudent($conversation, $body),
            'student_name' => $this->storeStudentName($conversation, $body),
            'student_classroom' => $this->storeStudentClassroom($conversation, $body),
            'phone' => $this->storePhone($conversation, $body),
            'email' => $this->storeEmail($conversation, $body),
            'cpf' => $this->storeCpf($conversation, $body),
            'review' => $this->handleReview($conversation, $body),
            default => false,
        };
    }

    public function promptAfterPurchaseCancellation(Conversation $conversation, string $intro = 'Compra cancelada. As mesas foram liberadas.'): void
    {
        $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
        unset(
            $metadata['event_sales_flow_active'],
            $metadata['event_sales_flow_step'],
            $metadata['event_sales_flow_data'],
            $metadata['event_sales_handoff_to_human']
        );
        $metadata[self::CANCELED_PURCHASE_FLAG] = true;
        $conversation->forceFill([
            'status' => 'waiting',
            'closed_by' => null,
            'closed_at' => null,
            'metadata' => $metadata,
        ])->save();
        $this->sendTextToCustomer(
            $conversation,
            $intro."\n\nO que deseja fazer?\n1. Iniciar uma nova compra\n2. Encerrar o atendimento",
            'payment.canceled_purchase_choice'
        );
    }

    public function promptExistingOrderIfNeeded(Conversation $conversation): bool
    {
        $conversation->loadMissing(['contact', 'whatsappInstance']);
        $pendingPayment = ConversationPayment::query()
            ->with('eventCart')
            ->where('conversation_id', $conversation->id)
            ->where('source', 'event_table_sale')
            ->where('status', 'pending')
            ->whereHas('eventCart', fn ($query) => $query
                ->where('status', EventCart::STATUS_AWAITING_PAYMENT)
                ->where('expires_at', '>', now()))
            ->latest('id')
            ->first();

        if ($pendingPayment?->eventCart) {
            $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
            $metadata[self::EXISTING_PAYMENT_FLAG] = true;
            $metadata['existing_payment_id'] = $pendingPayment->id;
            $metadata['existing_payment_event_cart_id'] = $pendingPayment->event_cart_id;
            $conversation->forceFill(['metadata' => $metadata])->save();
            $this->sendTextToCustomer(
                $conversation,
                "Encontrei um pedido aguardando pagamento no valor de {$pendingPayment->formattedAmount()}, reservado ate {$pendingPayment->eventCart->expires_at->format('d/m/Y H:i')}.\n\nO que deseja fazer?\n1. Reenviar o PIX atual\n2. Gerar um novo PIX\n3. Alterar o carrinho\n4. Cancelar o pedido",
                'payment.existing_pending'
            );

            return true;
        }

        $acknowledgedPaymentId = (int) (($conversation->metadata ?? [])['last_acknowledged_paid_payment_id'] ?? 0);
        $paidPayment = ConversationPayment::query()
            ->where('conversation_id', $conversation->id)
            ->where('source', 'event_table_sale')
            ->where('status', 'paid')
            ->latest('paid_at')
            ->latest('id')
            ->first();

        if ($paidPayment && $paidPayment->id !== $acknowledgedPaymentId) {
            $this->promptForAnotherPurchase($paidPayment);

            return true;
        }

        return false;
    }

    public function markPaymentAsPaid(ConversationPayment $payment, array $payload): void
    {
        $tenants = app(TenantContext::class);
        if (! $tenants->hasTenant()) {
            $tenants->run((int) $payment->organization_id, fn () => $this->markPaymentAsPaid($payment, $payload));

            return;
        }
        $tenants->assertOrganization((int) $payment->organization_id);
        if (! $this->eventPaymentLifecycle->markPaid($payment, $payload)) {
            return;
        }

        $payment->refresh();
        $payment->loadMissing(['conversation.contact', 'department']);

        $this->sendTextToCustomer(
            $payment->conversation()->firstOrFail(),
            'Pagamento confirmado com sucesso. Obrigado!',
            'payment.confirmed'
        );

        $this->sendPaymentReceipt($payment);
        $this->promptForAnotherPurchase($payment);
    }

    public function markPaymentAsInactive(ConversationPayment $payment, string $status, array $payload = []): void
    {
        $tenants = app(TenantContext::class);
        if (! $tenants->hasTenant()) {
            $tenants->run((int) $payment->organization_id, fn () => $this->markPaymentAsInactive($payment, $status, $payload));

            return;
        }
        $tenants->assertOrganization((int) $payment->organization_id);
        if (! $this->eventPaymentLifecycle->markInactive($payment, $status, $payload)) {
            return;
        }

        if ($status === 'failed' && $payment->event_cart_id) {
            $payment->refresh()->loadMissing(['conversation.contact', 'conversation.whatsappInstance', 'eventCart']);

            if ($payment->conversation && $payment->eventCart) {
                $this->offerPaymentRecovery($payment->conversation, $payment->eventCart, $payment->id);
            }
        } elseif (in_array($status, ['canceled', 'refunded'], true)) {
            $payment->refresh()->loadMissing(['conversation.contact', 'conversation.whatsappInstance', 'eventCart']);

            if ($payment->conversation) {
                $intro = $status === 'refunded'
                    ? 'O pagamento foi cancelado ou estornado no PagBank. O pedido foi cancelado e as mesas foram liberadas.'
                    : 'O pedido foi cancelado no PagBank e as mesas foram liberadas. O PIX anterior não deve mais ser pago.';
                $this->promptAfterPurchaseCancellation($payment->conversation, $intro);
            }
        }
    }

    public function startForEventCart(EventCart $cart, ?User $actor): string
    {
        $cart->loadMissing(['conversation.contact', 'conversation.currentDepartment', 'event', 'items.sector', 'items.tables']);
        $conversation = $cart->conversation;
        $department = $conversation->currentDepartment;
        if (! $department || ! $department->payment_enabled || ! $department->paymentMethodEnabled('pix') || ! $department->paymentProviderIsValidated()) {
            throw new RuntimeException('O pagamento PIX deste departamento nao esta disponivel.');
        }

        $cart = $this->eventPaymentLifecycle->beginCheckout($cart);
        $savedCustomer = $this->extractSavedCustomerData($conversation->contact);
        $metadata = $this->clearFlowMetadata($conversation->metadata ?? []);
        $metadata[self::FLOW_FLAG] = true;
        $metadata['payment_flow_step'] = $savedCustomer ? 'existing_contact_confirmation' : 'payer_name';
        $metadata['payment_flow_started_by_user_id'] = $actor?->id;
        $metadata['payment_flow_started_at'] = now()->toISOString();
        $metadata['payment_flow_department_id'] = $department->id;
        $metadata['payment_flow_data'] = [
            'phone' => $this->normalizePhoneForPayment((string) $conversation->contact?->phone),
            'cart_items' => $this->eventCartItems($cart),
            'saved_customer' => $savedCustomer,
            'event_cart_id' => $cart->id,
        ];
        $conversation->forceFill(['metadata' => $metadata])->save();
        $this->sendTextToCustomer($conversation, $savedCustomer ? $this->buildExistingContactMessage($savedCustomer) : 'Para finalizar a compra, informe o nome completo do solicitante.', 'event.payment.flow.started');

        return 'Checkout do evento iniciado.';
    }

    public function isFlowActive(Conversation $conversation): bool
    {
        return (bool) (($conversation->metadata ?? [])[self::FLOW_FLAG] ?? false);
    }

    private function storeProductSelection(Conversation $conversation, string $body): bool
    {
        $product = $this->resolveSelectedProduct($conversation, $body);

        if (! $product) {
            $this->sendTextToCustomer(
                $conversation,
                "Produto invalido.\n\n".$this->buildProductSelectionMessage($conversation->currentDepartment),
                'payment.flow.invalid_product'
            );

            return true;
        }

        $this->updateFlowData($conversation, [
            'pending_product' => [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'amount' => (int) $product->amount,
                'requires_student_context' => (bool) $product->requires_student_context,
            ],
        ], 'product_quantity');

        $this->sendTextToCustomer(
            $conversation,
            'Quantas unidades de "'.$product->name.'" voce deseja comprar? Responda apenas com numeros.',
            'payment.flow.ask_product_quantity'
        );

        return true;
    }

    private function storeProductQuantity(Conversation $conversation, string $body): bool
    {
        if (! ctype_digit($body) || (int) $body <= 0 || (int) $body > 999) {
            $this->sendTextToCustomer(
                $conversation,
                'Quantidade invalida. Informe um numero inteiro entre 1 e 999.',
                'payment.flow.invalid_product_quantity'
            );

            return true;
        }

        $data = $this->flowData($conversation);
        $pendingProduct = $data['pending_product'] ?? null;

        if (! is_array($pendingProduct) || blank($pendingProduct['id'] ?? null)) {
            $this->updateFlowData($conversation, [], 'product_selection');

            $this->sendTextToCustomer(
                $conversation,
                $this->buildProductSelectionMessage($conversation->currentDepartment),
                'payment.flow.product_selection_retry'
            );

            return true;
        }

        $quantity = (int) $body;
        $cartItems = $data['cart_items'] ?? [];
        $cartItems[] = [
            'product_id' => (int) $pendingProduct['id'],
            'name' => (string) $pendingProduct['name'],
            'description' => (string) ($pendingProduct['description'] ?? ''),
            'unit_amount' => (int) $pendingProduct['amount'],
            'quantity' => $quantity,
            'amount' => (int) $pendingProduct['amount'] * $quantity,
            'requires_student_context' => (bool) ($pendingProduct['requires_student_context'] ?? false),
        ];

        $this->updateFlowData($conversation, [
            'cart_items' => array_values($cartItems),
            'pending_product' => null,
        ], 'cart_action');

        $lines = [
            'Item adicionado ao carrinho:',
            '- '.$pendingProduct['name'].' x'.$quantity.' = '.BrazilianMoney::format((int) $pendingProduct['amount'] * $quantity),
            '',
            $this->buildCartSummary($cartItems),
            '',
            'Responda MAIS para incluir outro produto, FINALIZAR para continuar ou CANCELAR para encerrar.',
        ];

        $this->sendTextToCustomer(
            $conversation,
            implode("\n", $lines),
            'payment.flow.cart_updated'
        );

        return true;
    }

    private function handleCartAction(Conversation $conversation, string $body): bool
    {
        $normalized = Str::lower(Str::ascii($body));

        if (in_array($normalized, ['cancelar', 'cancela'], true)) {
            $eventCartId = (int) ($this->flowData($conversation)['event_cart_id'] ?? 0);
            if ($eventCartId > 0 && ($eventCart = EventCart::query()->find($eventCartId))) {
                $this->eventCartService->cancel($eventCart, 'customer_canceled_checkout');
            }
            $this->promptAfterPurchaseCancellation($conversation, 'Fluxo de cobranca cancelado. As reservas foram liberadas.');

            return true;
        }

        if (in_array($normalized, ['mais', 'adicionar', 'add'], true)) {
            $this->updateFlowData($conversation, [], 'product_selection');

            $this->sendTextToCustomer(
                $conversation,
                $this->buildProductSelectionMessage($conversation->currentDepartment),
                'payment.flow.product_selection_repeat'
            );

            return true;
        }

        if (! in_array($normalized, ['finalizar', 'continuar', 'seguir'], true)) {
            $this->sendTextToCustomer(
                $conversation,
                'Responda MAIS para incluir outro produto, FINALIZAR para continuar ou CANCELAR para encerrar.',
                'payment.flow.cart_action_invalid'
            );

            return true;
        }

        $this->continueAfterCart($conversation);

        return true;
    }

    private function handleExistingContactConfirmation(Conversation $conversation, string $body): bool
    {
        $normalized = Str::lower(Str::ascii($body));
        $savedCustomer = $this->flowData($conversation)['saved_customer'] ?? [];

        if (in_array($normalized, ['sim', 's'], true)) {
            $this->updateFlowData($conversation, [
                'payer_name' => $savedCustomer['payer_name'] ?? null,
                'email' => $savedCustomer['email'] ?? null,
                'cpf' => $savedCustomer['cpf'] ?? null,
                'related_to_student' => $savedCustomer['related_to_student'] ?? null,
                'student_name' => $savedCustomer['student_name'] ?? null,
                'student_classroom' => $savedCustomer['student_classroom'] ?? null,
            ], 'review');

            $this->advanceToNextDataStep($conversation);

            return true;
        }

        if (in_array($normalized, ['nao', 'n'], true)) {
            $this->updateFlowData($conversation, [
                'payer_name' => null,
                'email' => null,
                'cpf' => null,
                'related_to_student' => null,
                'student_name' => null,
                'student_classroom' => null,
            ], 'payer_name');

            $this->sendTextToCustomer(
                $conversation,
                'Informe o nome completo do solicitante.',
                'payment.flow.ask_payer_name'
            );

            return true;
        }

        $this->sendTextToCustomer(
            $conversation,
            'Responda SIM para reaproveitar os dados anteriores ou NAO para informar um novo cadastro.',
            'payment.flow.invalid_existing_contact_confirmation'
        );

        return true;
    }

    private function storePayerName(Conversation $conversation, string $body): bool
    {
        if (str_word_count($body) < 2) {
            $this->sendTextToCustomer(
                $conversation,
                'Informe o nome completo do solicitante.',
                'payment.flow.invalid_name'
            );

            return true;
        }

        $this->updateFlowData($conversation, [
            'payer_name' => $body,
        ], 'review');

        $this->advanceToNextDataStep($conversation);

        return true;
    }

    private function storeRelatedToStudent(Conversation $conversation, string $body): bool
    {
        $normalized = Str::lower(Str::ascii($body));

        if (in_array($normalized, ['sim', 's'], true)) {
            $this->updateFlowData($conversation, [
                'related_to_student' => true,
            ], 'student_name');

            $this->sendTextToCustomer(
                $conversation,
                'Informe o nome completo do aluno.',
                'payment.flow.ask_student_name'
            );

            return true;
        }

        if (in_array($normalized, ['nao', 'n'], true)) {
            $this->updateFlowData($conversation, [
                'related_to_student' => false,
                'student_name' => null,
                'student_classroom' => null,
            ], 'review');

            $this->advanceToNextDataStep($conversation);

            return true;
        }

        $this->sendTextToCustomer(
            $conversation,
            'Resposta invalida. Voce e responsavel por alguma aluna da ETEC? Responda: SIM ou NAO.',
            'payment.flow.invalid_related_to_student'
        );

        return true;
    }

    private function storeStudentName(Conversation $conversation, string $body): bool
    {
        $this->updateFlowData($conversation, [
            'student_name' => $body,
        ], 'student_classroom');

        $this->sendTextToCustomer(
            $conversation,
            'Informe a turma do aluno. Ex.: 2A, 3B, Enfermagem Modulo 2.',
            'payment.flow.ask_student_classroom'
        );

        return true;
    }

    private function storeStudentClassroom(Conversation $conversation, string $body): bool
    {
        $this->updateFlowData($conversation, [
            'student_classroom' => $body,
        ], 'review');

        $this->advanceToNextDataStep($conversation);

        return true;
    }

    private function storePhone(Conversation $conversation, string $body): bool
    {
        $phone = $this->normalizePhoneForPayment($body);

        if ($phone === null) {
            $this->sendTextToCustomer(
                $conversation,
                'Telefone invalido. Envie com DDD, apenas numeros, como no exemplo: 11999998888.',
                'payment.flow.invalid_phone'
            );

            return true;
        }

        $this->updateFlowData($conversation, [
            'phone' => $phone,
        ], 'review');

        $this->advanceToNextDataStep($conversation);

        return true;
    }

    private function storeEmail(Conversation $conversation, string $body): bool
    {
        if (! filter_var($body, FILTER_VALIDATE_EMAIL)) {
            $this->sendTextToCustomer(
                $conversation,
                'E-mail invalido. Envie novamente no formato nome@dominio.com.',
                'payment.flow.invalid_email'
            );

            return true;
        }

        $this->updateFlowData($conversation, [
            'email' => Str::lower($body),
        ], 'review');

        $this->advanceToNextDataStep($conversation);

        return true;
    }

    private function storeCpf(Conversation $conversation, string $body): bool
    {
        $cpf = preg_replace('/\D+/', '', $body) ?? '';

        if (! $this->isValidCpf($cpf)) {
            $this->sendTextToCustomer(
                $conversation,
                'CPF invalido. Envie novamente apenas com numeros ou no formato 000.000.000-00.',
                'payment.flow.invalid_cpf'
            );

            return true;
        }

        $this->updateFlowData($conversation, [
            'cpf' => $cpf,
        ], 'review');

        $this->advanceToNextDataStep($conversation);

        return true;
    }

    private function handleReview(Conversation $conversation, string $body): bool
    {
        $normalized = Str::lower(Str::ascii($body));

        if (in_array($normalized, ['cancelar', 'cancela'], true)) {
            $eventCartId = (int) ($this->flowData($conversation)['event_cart_id'] ?? 0);
            if ($eventCartId > 0 && ($eventCart = EventCart::query()->find($eventCartId))) {
                $this->eventCartService->cancel($eventCart, 'customer_canceled_checkout');
            }
            $this->promptAfterPurchaseCancellation($conversation, 'Fluxo de cobranca cancelado. As reservas foram liberadas.');

            return true;
        }

        if (! in_array($normalized, ['confirmar', 'confirma'], true)) {
            $this->sendTextToCustomer(
                $conversation,
                'Responda CONFIRMAR para gerar o PIX ou CANCELAR para encerrar.',
                'payment.flow.review_invalid'
            );

            return true;
        }

        $this->createChargeAndSendPixWithRecovery($conversation);

        return true;
    }

    private function continueAfterCart(Conversation $conversation): void
    {
        $savedCustomer = $this->extractSavedCustomerData($conversation->contact);

        if ($savedCustomer !== null) {
            $this->updateFlowData($conversation, [
                'saved_customer' => $savedCustomer,
            ], 'existing_contact_confirmation');

            $this->sendTextToCustomer(
                $conversation,
                $this->buildExistingContactMessage($savedCustomer),
                'payment.flow.existing_contact_confirmation'
            );

            return;
        }

        $this->updateFlowData($conversation, [], 'payer_name');

        $this->sendTextToCustomer(
            $conversation,
            'Informe o nome completo do solicitante.',
            'payment.flow.ask_payer_name'
        );
    }

    private function advanceToNextDataStep(Conversation $conversation): void
    {
        $data = $this->flowData($conversation);
        $cartItems = $this->normalizedCartItems($data['cart_items'] ?? []);
        $needsStudentContext = $this->cartNeedsStudentContext($data);
        $shouldAskStudentRelationship = $needsStudentContext || $cartItems === [];

        if (blank($data['payer_name'] ?? null)) {
            $this->updateFlowData($conversation, [], 'payer_name');
            $this->sendTextToCustomer($conversation, 'Informe o nome completo do solicitante.', 'payment.flow.ask_payer_name');

            return;
        }

        if ($shouldAskStudentRelationship && ! array_key_exists('related_to_student', $data)) {
            $this->updateFlowData($conversation, [], 'related_to_student');
            $this->sendTextToCustomer(
                $conversation,
                'Voce e responsavel por alguma aluna da ETEC? Responda: SIM ou NAO.',
                'payment.flow.ask_related_to_student'
            );

            return;
        }

        if ($needsStudentContext && (bool) ($data['related_to_student'] ?? false) && blank($data['student_name'] ?? null)) {
            $this->updateFlowData($conversation, [], 'student_name');
            $this->sendTextToCustomer($conversation, 'Informe o nome completo do aluno.', 'payment.flow.ask_student_name');

            return;
        }

        if ($needsStudentContext && (bool) ($data['related_to_student'] ?? false) && blank($data['student_classroom'] ?? null)) {
            $this->updateFlowData($conversation, [], 'student_classroom');
            $this->sendTextToCustomer(
                $conversation,
                'Informe a turma do aluno. Ex.: 2A, 3B, Enfermagem Modulo 2.',
                'payment.flow.ask_student_classroom'
            );

            return;
        }

        if (blank($data['phone'] ?? null)) {
            $this->updateFlowData($conversation, [], 'phone');
            $this->sendTextToCustomer($conversation, 'Informe o telefone do solicitante com DDD. Ex.: 11999998888.', 'payment.flow.ask_phone');

            return;
        }

        if (blank($data['email'] ?? null)) {
            $this->updateFlowData($conversation, [], 'email');
            $this->sendTextToCustomer($conversation, 'Informe o e-mail do solicitante.', 'payment.flow.ask_email');

            return;
        }

        if (blank($data['cpf'] ?? null)) {
            $this->updateFlowData($conversation, [], 'cpf');
            $this->sendTextToCustomer($conversation, 'Informe o CPF do solicitante.', 'payment.flow.ask_cpf');

            return;
        }

        $this->updateFlowData($conversation, [], 'review');

        $this->sendTextToCustomer(
            $conversation,
            $this->buildReviewMessage($conversation),
            'payment.flow.review'
        );
    }

    private function createChargeAndSendPix(Conversation $conversation): void
    {
        $conversation->loadMissing(['contact', 'currentDepartment', 'whatsappInstance']);
        $department = $conversation->currentDepartment;
        $data = $this->flowData($conversation);

        if (! $department) {
            throw new RuntimeException('Departamento da conversa nao encontrado.');
        }

        $eventCart = null;
        if ((int) ($data['event_cart_id'] ?? 0) > 0) {
            $eventCart = $this->eventPaymentLifecycle->validateForCharge((int) $data['event_cart_id']);
            $data['cart_items'] = $this->eventCartItems($eventCart);
        }
        $cartItems = $this->normalizedCartItems($data['cart_items'] ?? []);
        $amount = $cartItems !== [] ? $this->cartTotal($cartItems) : (int) (($department->payment_settings ?? [])['default_amount'] ?? 0);
        $description = $cartItems !== []
            ? $this->buildChargeDescription($cartItems)
            : trim((string) (($department->payment_settings ?? [])['default_description'] ?? ''));

        if ($amount <= 0 || $description === '') {
            throw new RuntimeException('Configure os produtos do departamento ou defina valor padrao e descricao da cobranca antes de usar /cobrar.');
        }

        $externalReference = $eventCart
            ? $this->nextEventCartPaymentReference($eventCart)
            : sprintf('conv-%d-dept-%d-%s', $conversation->id, $department->id, Str::lower(Str::random(8)));
        $providerResponse = $this->createProviderCharge(
            $department,
            $conversation,
            $data,
            $amount,
            $description,
            $externalReference,
            $cartItems
        );

        $normalizedCharge = $this->normalizeProviderChargeResponse($department, $providerResponse);

        $payment = DB::transaction(function () use ($conversation, $department, $data, $amount, $description, $externalReference, $providerResponse, $normalizedCharge, $cartItems, $eventCart) {
            $contact = $conversation->contact ?: Contact::query()->findOrFail($conversation->contact_id);
            $this->syncContactFromFlow($contact, $data);

            $primaryItem = count($cartItems) === 1 ? $cartItems[0] : null;
            $itemCount = collect($cartItems)->sum('quantity');

            $payment = ConversationPayment::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $department->id,
                'contact_id' => $contact->id,
                'created_by' => ($conversation->metadata ?? [])['payment_flow_started_by_user_id'] ?? null,
                'product_id' => $primaryItem['product_id'] ?? null,
                'source' => $eventCart ? 'event_table_sale' : 'standard_sale',
                'event_cart_id' => $eventCart?->id,
                'provider' => (string) $department->payment_provider,
                'payment_method' => $normalizedCharge['payment_method'],
                'status' => 'pending',
                'amount' => $amount,
                'currency' => 'BRL',
                'product_name' => $primaryItem['name'] ?? ($cartItems !== [] ? 'Carrinho com '.$itemCount.' item(ns)' : null),
                'unit_amount' => $primaryItem['unit_amount'] ?? $amount,
                'quantity' => $primaryItem['quantity'] ?? 1,
                'provider_payment_id' => $normalizedCharge['provider_payment_id'],
                'provider_customer_id' => $normalizedCharge['provider_customer_id'],
                'external_reference' => $externalReference,
                'description' => $description,
                'pix_copy_paste' => $normalizedCharge['pix_copy_paste'],
                'payment_url' => $normalizedCharge['payment_url'],
                'qr_code_base64' => $normalizedCharge['qr_code_base64'],
                'expires_at' => $normalizedCharge['expires_at'],
                'payer_snapshot' => [
                    'payer_name' => $data['payer_name'] ?? null,
                    'related_to_student' => $data['related_to_student'] ?? false,
                    'student_name' => $data['student_name'] ?? null,
                    'student_classroom' => $data['student_classroom'] ?? null,
                    'email' => $data['email'] ?? null,
                    'cpf' => $data['cpf'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'items' => $cartItems,
                ],
                'items_snapshot' => $cartItems !== [] ? $cartItems : null,
                'provider_payload' => $providerResponse,
            ]);

            if ($eventCart) {
                $this->eventPaymentLifecycle->markAwaitingPayment($eventCart, $payment);
            }

            if (filled($payment->qr_code_base64)) {
                try {
                    $storedQr = $this->storeProviderQrCode($payment);
                    $payment->forceFill([
                        'qr_code_storage_disk' => $storedQr['storage_disk'],
                        'qr_code_storage_path' => $storedQr['storage_path'],
                    ])->save();
                } catch (Throwable $exception) {
                    Log::warning('Payment PIX QR Code image could not be stored; continuing with copy-and-paste code.', [
                        'payment_id' => $payment->id,
                        'conversation_id' => $conversation->id,
                        'provider' => $payment->provider,
                        'exception' => $exception::class,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            $this->sendPixMessages($conversation, $payment);
            $conversation->forceFill([
                'metadata' => $this->clearFlowMetadata($conversation->metadata ?? []),
            ])->save();

            return $payment;
        });

        Log::info('PIX payment created and customer notification flow completed.', [
            'payment_id' => $payment->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'provider' => $payment->provider,
            'provider_payment_id' => $payment->provider_payment_id,
            'qr_image_available' => filled($payment->qr_code_storage_path),
        ]);
    }

    private function createProviderCharge(
        Department $department,
        Conversation $conversation,
        array $data,
        int $amount,
        string $description,
        string $externalReference,
        array $cartItems
    ): array {
        $payer = [
            'name' => (string) $data['payer_name'],
            'email' => (string) $data['email'],
            'tax_id' => $this->formatCpf((string) $data['cpf']),
            'cellphone' => (string) $data['phone'],
        ];

        return match ((string) $department->payment_provider) {
            'asaas' => $this->asaasService->createCharge(
                $department,
                $conversation,
                $payer,
                $amount,
                $description,
                $externalReference,
                $cartItems
            ),
            'pagbank' => $this->pagBankService->createPixCharge(
                $department,
                $conversation,
                $payer,
                $amount,
                $description,
                $externalReference,
                $cartItems
            ),
            default => $this->abacatePayService->createPixCharge(
                $department,
                $conversation,
                $payer,
                $amount,
                $description,
                $externalReference,
                $cartItems
            ),
        };
    }

    private function normalizeProviderChargeResponse(Department $department, array $providerResponse): array
    {
        return match ((string) $department->payment_provider) {
            'asaas' => [
                'provider_payment_id' => $providerResponse['id'] ?? null,
                'provider_customer_id' => $providerResponse['local_customer_id'] ?? $providerResponse['customer'] ?? null,
                'payment_method' => $providerResponse['local_payment_method'] ?? strtolower((string) ($providerResponse['billingType'] ?? 'undefined')),
                'payment_url' => $providerResponse['invoiceUrl'] ?? $providerResponse['bankSlipUrl'] ?? null,
                'pix_copy_paste' => $providerResponse['local_pix_copy_paste'] ?? null,
                'qr_code_base64' => $providerResponse['local_qr_code_base64'] ?? null,
                'expires_at' => $providerResponse['local_pix_expiration_date'] ?? $providerResponse['local_expiration_date'] ?? null,
            ],
            'pagbank' => [
                'provider_payment_id' => $providerResponse['id'] ?? null,
                'provider_customer_id' => $providerResponse['customer']['id'] ?? null,
                'payment_method' => 'pix',
                'payment_url' => null,
                'pix_copy_paste' => $providerResponse['local_pix_copy_paste']
                    ?? $providerResponse['charges'][0]['qr_code']['text']
                    ?? $providerResponse['qr_codes'][0]['text']
                    ?? null,
                'qr_code_base64' => $providerResponse['local_qr_code_base64'] ?? null,
                'expires_at' => $providerResponse['local_pix_expiration_date']
                    ?? $providerResponse['charges'][0]['payment_method']['pix']['expiration_date']
                    ?? $providerResponse['qr_codes'][0]['expiration_date']
                    ?? null,
            ],
            default => [
                'provider_payment_id' => $providerResponse['data']['id'] ?? null,
                'provider_customer_id' => $providerResponse['data']['customer']['id'] ?? null,
                'payment_method' => 'pix',
                'payment_url' => null,
                'pix_copy_paste' => $providerResponse['data']['brCode'] ?? null,
                'qr_code_base64' => $providerResponse['data']['brCodeBase64'] ?? null,
                'expires_at' => $providerResponse['data']['expiresAt'] ?? null,
            ],
        };
    }

    private function storeProviderQrCode(ConversationPayment $payment): array
    {
        return match ((string) $payment->provider) {
            'pagbank' => $this->pagBankService->storeQrCodePng($payment, (string) $payment->qr_code_base64),
            default => $this->abacatePayService->storeQrCodePng($payment, (string) $payment->qr_code_base64),
        };
    }

    private function createChargeAndSendPixWithRecovery(Conversation $conversation): void
    {
        $attempt = 0;

        while ($attempt < 2) {
            try {
                $this->createChargeAndSendPix($conversation);

                return;
            } catch (Throwable $exception) {
                $attempt++;

                if ($attempt === 1 && $this->shouldRetryChargeCreation($exception)) {
                    Log::info('Payment flow charge creation will retry automatically.', [
                        'conversation_id' => $conversation->id,
                        'department_id' => $conversation->current_department_id,
                        'exception' => $exception::class,
                        'error' => $exception->getMessage(),
                    ]);

                    continue;
                }

                $this->handleChargeCreationFailure($conversation, $exception, $attempt);

                return;
            }
        }
    }

    private function handleChargeCreationFailure(Conversation $conversation, Throwable $exception, int $attempt): void
    {
        Log::warning('Payment flow charge creation failed.', [
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'attempt' => $attempt,
            'exception' => $exception::class,
            'error' => $exception->getMessage(),
        ]);

        if ($exception instanceof PaymentProviderChargeException) {
            if ($exception->isDeclined()) {
                $eventCartId = (int) ($this->flowData($conversation)['event_cart_id'] ?? 0);
                $eventCart = $eventCartId > 0 ? EventCart::query()->find($eventCartId) : null;

                if ($eventCart && $this->eventPaymentLifecycle->reopenCheckoutAfterImmediateDecline($eventCart)) {
                    $this->offerPaymentRecovery($conversation, $eventCart->fresh(), null);

                    return;
                }
            }

            $field = $exception->invalidCustomerField();

            if ($field !== null) {
                $this->returnFlowToInvalidField($conversation, $field, $exception);

                return;
            }
        }

        $metadata = $conversation->metadata ?? [];
        $metadata['payment_flow_last_error'] = [
            'message' => $exception->getMessage(),
            'at' => now()->toISOString(),
            'attempt' => $attempt,
        ];
        $metadata['payment_flow_step'] = 'review';

        $conversation->forceFill([
            'metadata' => $metadata,
        ])->save();

        $this->sendTextToCustomer(
            $conversation,
            'Nao foi possivel gerar o PIX agora. Fiz uma nova tentativa automatica, mas a cobranca ainda nao foi concluida. Responda CONFIRMAR para tentar novamente.',
            'payment.flow.charge_failed'
        );
    }

    private function shouldRetryChargeCreation(Throwable $exception): bool
    {
        if ($exception instanceof PaymentProviderChargeException) {
            return $exception->shouldRetryAutomatically();
        }

        return true;
    }

    private function sendPixMessages(Conversation $conversation, ConversationPayment $payment): void
    {
        if (filled($payment->payment_url)) {
            $methods = match ($payment->payment_method) {
                'pix' => 'PIX',
                'credit_card' => 'cartão',
                'boleto' => 'boleto',
                default => 'PIX, cartão ou boleto',
            };
            $this->sendTextToCustomer(
                $conversation,
                "Pagamento gerado com sucesso. Escolha {$methods} no ambiente seguro de pagamento:\n\n{$payment->payment_url}",
                'payment.checkout_link_sent'
            );
        }

        if (blank($payment->pix_copy_paste)) {
            return;
        }

        $this->sendTextToCustomer(
            $conversation,
            "Pagamento gerado com sucesso.\n\nEnviei o codigo PIX em uma mensagem separada para facilitar a copia.\n\nTambem enviei o QR Code nesta conversa.",
            'payment.pix_info_sent'
        );

        $this->sendTextToCustomer(
            $conversation,
            trim((string) $payment->pix_copy_paste),
            'payment.pix_copy_paste_sent'
        );

        if (! $payment->qr_code_storage_disk || ! $payment->qr_code_storage_path) {
            return;
        }

        $message = $this->messageService->createSystemOutboundMediaMessage(
            $conversation,
            'QR Code PIX',
            'image',
            'image/png',
            [
                'source' => 'payment_qr',
                'payment_id' => $payment->id,
                'internal_media' => [
                    'status' => 'pending',
                    'source' => 'payment_qr',
                    'payment_id' => $payment->id,
                    'attempts' => 0,
                ],
            ]
        );
        $this->deliverGeneratedAttachment($message, $payment);
    }

    private function createQrAttachment(ConversationMessage $message, ConversationPayment $payment): ConversationAttachment
    {
        $existing = $message->attachments()->first();
        if ($existing) {
            return $existing;
        }

        $disk = Storage::disk((string) $payment->qr_code_storage_disk);
        $binary = $disk->get((string) $payment->qr_code_storage_path);
        $stored = $this->attachmentService->storeBinaryAttachment((int) $payment->organization_id, $binary, 'qr-code-pix.png');

        try {
            return $this->attachmentService->createAttachmentRecord($message, array_merge($stored, [
                'media_type' => 'image',
                'mime_type' => 'image/png',
                'display_name' => 'qr-code-pix.png',
                'original_name' => 'qr-code-pix.png',
                'metadata' => [
                    'source' => 'payment_qr',
                    'payment_id' => $payment->id,
                ],
            ]));
        } catch (Throwable $exception) {
            if ($this->attachmentService->compensateStoredAttachment($stored, (int) $payment->organization_id, (int) $message->id)) {
                $this->attachmentService->releaseQuota((int) $payment->organization_id, (int) $stored['file_size']);
            }
            throw $exception;
        }
    }

    private function syncContactFromFlow(Contact $contact, array $data): void
    {
        $contact->forceFill([
            'name' => $data['payer_name'] ?? $contact->name,
            'phone' => $data['phone'] ?? $contact->phone,
            'email' => $data['email'] ?? $contact->email,
            'document' => $this->formatCpf((string) ($data['cpf'] ?? $contact->document)),
            'student_name' => $data['student_name'] ?? $contact->student_name,
            'metadata' => array_merge($contact->metadata ?? [], [
                'payment_student_classroom' => $data['student_classroom'] ?? null,
                'payment_related_to_student' => (bool) ($data['related_to_student'] ?? false),
            ]),
        ])->save();
    }

    private function buildReviewMessage(Conversation $conversation): string
    {
        $data = $this->flowData($conversation);
        $related = (bool) ($data['related_to_student'] ?? false);
        $cartItems = $this->normalizedCartItems($data['cart_items'] ?? []);

        $lines = [
            'Confira os dados da cobranca:',
            '',
        ];

        if ($cartItems !== []) {
            $lines[] = 'Itens selecionados:';

            foreach ($cartItems as $item) {
                $lines[] = '- '.$item['name'].' x'.$item['quantity'].' = '.BrazilianMoney::format($item['amount']);
            }

            $lines[] = 'Total: '.BrazilianMoney::format($this->cartTotal($cartItems));
            $lines[] = '';
        }

        $lines[] = 'Solicitante: '.($data['payer_name'] ?? '-');
        $lines[] = 'Telefone: '.($data['phone'] ?? '-');
        $lines[] = 'E-mail: '.($data['email'] ?? '-');
        $lines[] = 'CPF: '.$this->formatCpf((string) ($data['cpf'] ?? ''));
        $lines[] = 'Relacionado a aluno: '.($related ? 'Sim' : 'Nao');

        if ($related) {
            $lines[] = 'Aluno: '.($data['student_name'] ?? '-');
            $lines[] = 'Turma: '.($data['student_classroom'] ?? '-');
        }

        $lines[] = '';
        $lines[] = 'Responda CONFIRMAR para gerar o PIX ou CANCELAR para encerrar.';

        return implode("\n", $lines);
    }

    private function updateFlowData(Conversation $conversation, array $data, string $nextStep): void
    {
        $metadata = $conversation->metadata ?? [];
        $currentData = $metadata['payment_flow_data'] ?? [];
        $metadata['payment_flow_data'] = array_merge($currentData, $data);
        $metadata['payment_flow_step'] = $nextStep;

        $conversation->forceFill([
            'metadata' => $metadata,
        ])->save();
    }

    private function clearFlowMetadata(array $metadata): array
    {
        unset(
            $metadata[self::FLOW_FLAG],
            $metadata['payment_flow_step'],
            $metadata['payment_flow_started_by_user_id'],
            $metadata['payment_flow_started_at'],
            $metadata['payment_flow_department_id'],
            $metadata['payment_flow_data'],
            $metadata['payment_flow_last_error']
        );

        return $metadata;
    }

    private function clearOutcomeMetadata(array $metadata): array
    {
        unset(
            $metadata[self::RECOVERY_FLAG],
            $metadata['payment_recovery_step'],
            $metadata['payment_recovery_payment_id'],
            $metadata['payment_recovery_event_cart_id'],
            $metadata[self::POST_PAYMENT_FLAG],
            $metadata['post_payment_payment_id'],
            $metadata[self::EXISTING_PAYMENT_FLAG],
            $metadata['existing_payment_id'],
            $metadata['existing_payment_event_cart_id'],
            $metadata[self::CANCELED_PURCHASE_FLAG]
        );

        return $metadata;
    }

    private function handleExistingPaymentChoice(Conversation $conversation, ConversationMessage $message): bool
    {
        $choice = Str::lower(Str::ascii(trim((string) $message->body)));
        $paymentId = (int) (($conversation->metadata ?? [])['existing_payment_id'] ?? 0);
        $payment = ConversationPayment::query()->with('eventCart')->find($paymentId);

        if (! $payment || $payment->status !== 'pending' || ! $payment->eventCart || $payment->eventCart->status !== EventCart::STATUS_AWAITING_PAYMENT || $payment->eventCart->isExpired()) {
            $conversation->forceFill(['metadata' => $this->clearOutcomeMetadata($conversation->metadata ?? [])])->save();
            $this->sendTextToCustomer($conversation, 'Esse pedido nao esta mais aguardando pagamento. Envie uma nova mensagem para consultar as opcoes atuais.', 'payment.existing_stale');

            return true;
        }

        if (in_array($choice, ['1', 'reenviar', 'pix atual'], true)) {
            $this->sendPixMessages($conversation, $payment);
            $this->sendTextToCustomer($conversation, 'O PIX atual foi reenviado e continua valido ate '.$payment->eventCart->expires_at->format('d/m/Y H:i').'.', 'payment.existing_resent');

            return true;
        }

        if (in_array($choice, ['2', 'novo pix', 'gerar novo pix'], true)) {
            $cart = $payment->eventCart;
            $this->eventPaymentLifecycle->markInactive($payment, 'failed', ['reason' => 'customer_requested_new_pix']);
            $conversation->forceFill(['metadata' => $this->clearOutcomeMetadata($conversation->metadata ?? [])])->save();
            $this->startForEventCart($cart->fresh(), null);

            return true;
        }

        if (in_array($choice, ['3', 'alterar', 'alterar carrinho', 'carrinho'], true)) {
            $cart = $payment->eventCart;
            $this->eventPaymentLifecycle->markInactive($payment, 'failed', ['reason' => 'customer_requested_cart_change']);
            $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
            $metadata['event_sales_flow_active'] = true;
            $metadata['event_sales_flow_step'] = 'cart_action';
            $metadata['event_sales_flow_data'] = ['event_id' => $cart->event_id, 'event_cart_id' => $cart->id];
            $conversation->forceFill(['metadata' => $metadata])->save();
            $this->sendTextToCustomer($conversation, "Seu carrinho foi reaberto.\n\nDeseja:\n1. Escolher outro setor\n2. Ver carrinho\n3. Finalizar compra\n4. Cancelar", 'payment.existing_cart_reopened');

            return true;
        }

        if (in_array($choice, ['4', 'cancelar', 'cancela'], true)) {
            $this->eventCartService->cancel($payment->eventCart, 'existing_payment_customer_canceled');
            $this->promptAfterPurchaseCancellation($conversation, 'Pedido cancelado. As mesas foram liberadas.');

            return true;
        }

        $this->sendTextToCustomer($conversation, "Opcao invalida. Responda:\n1. Reenviar o PIX atual\n2. Gerar um novo PIX\n3. Alterar o carrinho\n4. Cancelar o pedido", 'payment.existing_invalid_choice');

        return true;
    }

    private function offerPaymentRecovery(Conversation $conversation, EventCart $cart, ?int $paymentId): void
    {
        $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
        $metadata[self::RECOVERY_FLAG] = true;
        $metadata['payment_recovery_step'] = 'choice';
        $metadata['payment_recovery_payment_id'] = $paymentId;
        $metadata['payment_recovery_event_cart_id'] = $cart->id;
        $conversation->forceFill(['metadata' => $metadata])->save();

        $this->sendTextToCustomer(
            $conversation,
            "O pagamento nao foi aprovado pelo provider, mas suas mesas continuam reservadas ate {$cart->expires_at->format('d/m/Y H:i')}.\n\nO que deseja fazer?\n1. Alterar ou tentar novamente a forma de pagamento\n2. Alterar o carrinho\n3. Cancelar a compra",
            'payment.declined_recovery'
        );
    }

    private function handlePaymentRecoveryChoice(Conversation $conversation, ConversationMessage $message): bool
    {
        $choice = Str::lower(Str::ascii(trim((string) $message->body)));
        $cartId = (int) (($conversation->metadata ?? [])['payment_recovery_event_cart_id'] ?? 0);
        $cart = EventCart::query()->with(['event', 'items.sector', 'items.tables'])->find($cartId);

        if (! $cart || $cart->status !== EventCart::STATUS_OPEN || $cart->isExpired()) {
            $conversation->forceFill(['metadata' => $this->clearOutcomeMetadata($conversation->metadata ?? [])])->save();
            $this->sendTextToCustomer($conversation, 'A reserva expirou. Envie uma nova mensagem para iniciar outra compra.', 'payment.recovery_expired');

            return true;
        }

        if (in_array($choice, ['1', 'tentar', 'pagamento', 'pagar', 'forma de pagamento'], true)) {
            $conversation->forceFill(['metadata' => $this->clearOutcomeMetadata($conversation->metadata ?? [])])->save();
            $this->startForEventCart($cart, null);

            return true;
        }

        if (in_array($choice, ['2', 'alterar', 'carrinho', 'alterar carrinho'], true)) {
            $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
            $metadata['event_sales_flow_active'] = true;
            $metadata['event_sales_flow_step'] = 'cart_action';
            $metadata['event_sales_flow_data'] = [
                'event_id' => $cart->event_id,
                'event_cart_id' => $cart->id,
            ];
            $conversation->forceFill(['metadata' => $metadata])->save();
            $this->sendTextToCustomer(
                $conversation,
                "Seu carrinho foi reaberto.\n\nDeseja:\n1. Escolher outro setor\n2. Ver carrinho\n3. Finalizar compra\n4. Cancelar",
                'payment.recovery_cart_reopened'
            );

            return true;
        }

        if (in_array($choice, ['3', 'cancelar', 'cancela'], true)) {
            $this->eventCartService->cancel($cart, 'payment_declined_customer_canceled');
            $this->promptAfterPurchaseCancellation($conversation);

            return true;
        }

        $this->sendTextToCustomer(
            $conversation,
            "Opcao invalida. Responda:\n1. Alterar ou tentar novamente a forma de pagamento\n2. Alterar o carrinho\n3. Cancelar a compra",
            'payment.recovery_invalid_choice'
        );

        return true;
    }

    private function promptForAnotherPurchase(ConversationPayment $payment): void
    {
        $conversation = $payment->conversation;

        if (! $conversation || ! $payment->event_cart_id) {
            return;
        }

        $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
        $metadata[self::POST_PAYMENT_FLAG] = true;
        $metadata['post_payment_payment_id'] = $payment->id;
        $conversation->forceFill(['metadata' => $metadata])->save();
        $this->sendTextToCustomer(
            $conversation,
            "Deseja comprar mais alguma coisa?\n1. Sim\n2. Nao",
            'payment.post_purchase_choice'
        );
    }

    private function handleCanceledPurchaseChoice(Conversation $conversation, ConversationMessage $message): bool
    {
        $choice = Str::lower(Str::ascii(trim((string) $message->body)));

        if (in_array($choice, ['1', 'sim', 's', 'iniciar', 'nova compra', 'comprar', 'oi', 'ola'], true)) {
            $this->restartEventSalesAutomation($conversation);

            return true;
        }

        if (in_array($choice, ['2', 'nao', 'n', 'encerrar', 'fechar', 'sair'], true)) {
            $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
            $this->sendTextToCustomer($conversation, 'Tudo certo. Este atendimento sera encerrado. Quando precisar, envie uma nova mensagem.', 'payment.canceled_purchase_closed');
            $conversation->forceFill([
                'status' => 'closed',
                'closed_by' => null,
                'closed_at' => now(),
                'metadata' => $metadata,
            ])->save();
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'conversation.closed',
                'description' => 'Atendimento encerrado automaticamente apos o cancelamento da compra.',
                'metadata' => ['source' => 'canceled_purchase_choice'],
            ]);

            return true;
        }

        $this->sendTextToCustomer(
            $conversation,
            "Opcao invalida. Responda:\n1. Iniciar uma nova compra\n2. Encerrar o atendimento",
            'payment.canceled_purchase_invalid_choice'
        );

        return true;
    }

    private function handlePostPaymentChoice(Conversation $conversation, ConversationMessage $message): bool
    {
        $choice = Str::lower(Str::ascii(trim((string) $message->body)));

        if (in_array($choice, ['1', 'sim', 's'], true)) {
            $metadata = $conversation->metadata ?? [];
            $metadata['last_acknowledged_paid_payment_id'] = (int) ($metadata['post_payment_payment_id'] ?? 0);
            $conversation->forceFill(['metadata' => $metadata])->save();
            $this->restartEventSalesAutomation($conversation);

            return true;
        }

        if (in_array($choice, ['2', 'nao', 'n'], true)) {
            $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));
            $metadata['last_acknowledged_paid_payment_id'] = (int) (($conversation->metadata ?? [])['post_payment_payment_id'] ?? 0);
            unset($metadata['event_sales_flow_active'], $metadata['event_sales_flow_step'], $metadata['event_sales_flow_data']);
            $this->sendTextToCustomer($conversation, 'Compra concluida. Obrigado! Este atendimento sera encerrado.', 'payment.post_purchase_closed');
            $conversation->forceFill([
                'status' => 'closed',
                'closed_by' => null,
                'closed_at' => now(),
                'metadata' => $metadata,
            ])->save();
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'event_type' => 'conversation.closed',
                'description' => 'Atendimento encerrado automaticamente apos a conclusao da compra.',
                'metadata' => ['source' => 'post_payment_choice'],
            ]);

            return true;
        }

        $this->sendTextToCustomer($conversation, "Opcao invalida. Deseja comprar mais alguma coisa?\n1. Sim\n2. Nao", 'payment.post_purchase_invalid_choice');

        return true;
    }

    private function restartEventSalesAutomation(Conversation $conversation): void
    {
        $conversation->loadMissing('currentDepartment');
        $department = $conversation->currentDepartment;
        $events = $department
            ? Event::query()
                ->where('organization_id', $department->organization_id)
                ->where('status', Event::STATUS_ACTIVE)
                ->where('sales_start_at', '<=', now())
                ->where('sales_end_at', '>=', now())
                ->where(function ($query) use ($department) {
                    $query->where('available_to_all_enabled_departments', true)
                        ->orWhereHas('departments', fn ($departmentQuery) => $departmentQuery->where('departments.id', $department->id));
                })
                ->orderBy('starts_at')
                ->get()
            : collect();

        $metadata = $this->clearOutcomeMetadata($this->clearFlowMetadata($conversation->metadata ?? []));

        if ($events->isEmpty()) {
            $conversation->forceFill(['metadata' => $metadata])->save();
            $this->sendTextToCustomer($conversation, 'No momento nao ha outros eventos com vendas abertas.', 'payment.post_purchase_no_events');

            return;
        }

        $metadata['event_sales_flow_active'] = true;
        $metadata['event_sales_flow_step'] = 'event_selection';
        $metadata['event_sales_started_at'] = now()->toISOString();
        $metadata['event_sales_flow_data'] = [];
        $conversation->forceFill(['metadata' => $metadata])->save();
        $eventLines = $events->values()->map(fn (Event $event, int $index) => ($index + 1).'. '.$event->name.' — '.$event->starts_at->format('d/m/Y H:i').($event->location ? ' — '.$event->location : ''))->implode("\n");
        $this->sendTextToCustomer($conversation, "Eventos disponiveis:\n\n{$eventLines}\n\nResponda com o numero do evento.", 'payment.post_purchase_restarted');
    }

    private function sendTextToCustomer(Conversation $conversation, string $body, string $eventType): void
    {
        $message = $this->messageService->createSystemOutboundMessage($conversation, $body, [
            'source' => 'payment_flow',
            'event_type' => $eventType,
        ]);

        try {
            $response = $this->sendTextThroughProvider($conversation, $body);
            if (! ($response['ok'] ?? false)) {
                $this->messageService->markAsFailed($message, $response);

                return;
            }

            $this->messageService->markAsSent($message, $response);
        } catch (Throwable $exception) {
            Log::warning('Payment flow outbound message failed.', [
                'conversation_id' => $conversation->id,
                'event_type' => $eventType,
                'exception' => $exception::class,
            ]);

            $this->messageService->markAsFailed($message, [
                'message' => 'Falha inesperada ao enviar mensagem do fluxo de cobranca.',
            ]);
        }
    }

    private function sendTextThroughProvider(Conversation $conversation, string $body): array
    {
        $tenants = app(TenantContext::class);
        if (! $tenants->hasTenant()) {
            return $tenants->run((int) $conversation->organization_id,
                fn () => $this->sendTextThroughProvider($conversation, $body));
        }
        $tenants->assertOrganization((int) $conversation->organization_id);
        $instance = $conversation->whatsappInstance;

        if (! $instance) {
            throw new RuntimeException('Conversa sem instancia WhatsApp associada.');
        }

        return $instance->isCloudApiProvider()
            ? $this->whatsAppCloudApiService->sendText($instance, (string) $conversation->contact?->phone, $body)
            : $this->evolutionGoService->sendText($instance, (string) $conversation->contact?->phone, $body);
    }

    private function sendAttachmentThroughProvider(Conversation $conversation, ConversationAttachment $attachment, ?string $caption = null): array
    {
        $tenants = app(TenantContext::class);
        if (! $tenants->hasTenant()) {
            return $tenants->run((int) $conversation->organization_id,
                fn () => $this->sendAttachmentThroughProvider($conversation, $attachment, $caption));
        }
        $tenants->assertOrganization((int) $conversation->organization_id);
        $instance = $conversation->whatsappInstance;

        if (! $instance) {
            throw new RuntimeException('Conversa sem instancia WhatsApp associada.');
        }

        return $instance->isCloudApiProvider()
            ? $this->whatsAppCloudApiService->sendAttachment($instance, (string) $conversation->contact?->phone, $attachment, $caption)
            : $this->evolutionGoService->sendAttachment($instance, (string) $conversation->contact?->phone, $attachment, $caption);
    }

    private function flowData(Conversation $conversation): array
    {
        return ($conversation->metadata ?? [])['payment_flow_data'] ?? [];
    }

    private function returnFlowToInvalidField(
        Conversation $conversation,
        string $field,
        PaymentProviderChargeException $exception
    ): void {
        $metadata = $conversation->metadata ?? [];
        $metadata['payment_flow_last_error'] = [
            'message' => $exception->getMessage(),
            'at' => now()->toISOString(),
            'field' => $field,
        ];

        $conversation->forceFill([
            'metadata' => $metadata,
        ])->save();

        $this->updateFlowData($conversation, [], match ($field) {
            'payer_name' => 'payer_name',
            'phone' => 'phone',
            'email' => 'email',
            'cpf' => 'cpf',
            default => 'review',
        });

        $this->sendTextToCustomer(
            $conversation,
            match ($field) {
                'payer_name' => 'O provider recusou o nome do solicitante. Informe novamente o nome completo.',
                'phone' => 'O provider recusou o telefone do solicitante. Informe novamente o telefone com DDD. Ex.: 11999998888.',
                'email' => 'O provider recusou o e-mail do solicitante. Informe novamente o e-mail.',
                'cpf' => 'O provider recusou o CPF do solicitante. Informe novamente o CPF.',
                default => 'Nao foi possivel validar os dados enviados ao provider. Revise e confirme novamente.',
            },
            match ($field) {
                'payer_name' => 'payment.flow.provider_invalid_name',
                'phone' => 'payment.flow.provider_invalid_phone',
                'email' => 'payment.flow.provider_invalid_email',
                'cpf' => 'payment.flow.provider_invalid_cpf',
                default => 'payment.flow.provider_invalid_data',
            }
        );
    }

    private function sendPaymentReceipt(ConversationPayment $payment): void
    {
        $conversation = $payment->conversation;

        if (! $conversation) {
            return;
        }

        $message = $this->messageService->createSystemOutboundMediaMessage(
            $conversation,
            'Comprovante de pagamento',
            'document',
            'application/pdf',
            [
                'source' => 'payment_receipt',
                'payment_id' => $payment->id,
                'internal_media' => [
                    'status' => 'pending',
                    'source' => 'payment_receipt',
                    'payment_id' => $payment->id,
                    'attempts' => 0,
                ],
            ]
        );
        $this->deliverGeneratedAttachment($message, $payment);
    }

    private function createReceiptAttachment(ConversationMessage $message, ConversationPayment $payment): ConversationAttachment
    {
        $existing = $message->attachments()->first();
        if ($existing) {
            return $existing;
        }

        $binary = $this->buildReceiptPdfBinary($payment);
        $filename = 'Comprovante de Pagamento.pdf';
        $stored = $this->attachmentService->storeBinaryAttachment((int) $payment->organization_id, $binary, $filename);

        try {
            return $this->attachmentService->createAttachmentRecord($message, array_merge($stored, [
                'media_type' => 'document',
                'mime_type' => 'application/pdf',
                'display_name' => $filename,
                'original_name' => $filename,
                'metadata' => [
                    'source' => 'payment_receipt',
                    'payment_id' => $payment->id,
                ],
            ]));
        } catch (Throwable $exception) {
            if ($this->attachmentService->compensateStoredAttachment($stored, (int) $payment->organization_id, (int) $message->id)) {
                $this->attachmentService->releaseQuota((int) $payment->organization_id, (int) $stored['file_size']);
            }
            throw $exception;
        }
    }

    public function retryGeneratedAttachment(ConversationMessage $message): void
    {
        if ($message->direction !== 'outbound' || $message->sender_type !== 'system') {
            return;
        }

        $internal = $message->payload['internal_media'] ?? null;
        if (! is_array($internal) || ! in_array($internal['status'] ?? null, self::INTERNAL_MEDIA_RECOVERABLE_STATUSES, true)) {
            return;
        }

        $tenants = app(TenantContext::class);
        if (! $tenants->hasTenant()) {
            $tenants->run((int) $message->organization_id, fn () => $this->retryGeneratedAttachment($message));

            return;
        }
        $tenants->assertOrganization((int) $message->organization_id);

        Cache::lock('generated-attachment:'.$message->organization_id.':'.$message->id, 240)
            ->block(5, function () use ($message): void {
                $lockedMessage = ConversationMessage::query()
                    ->where('organization_id', $message->organization_id)
                    ->find($message->id);
                if (! $lockedMessage || in_array($lockedMessage->status, ['sent', 'read'], true)) {
                    return;
                }

                $paymentId = (int) ($lockedMessage->payload['internal_media']['payment_id'] ?? 0);
                $payment = ConversationPayment::query()
                    ->where('organization_id', $lockedMessage->organization_id)
                    ->where('conversation_id', $lockedMessage->conversation_id)
                    ->find($paymentId);
                if (! $payment) {
                    $this->markInternalMediaFailure($lockedMessage, 'source_missing', 'internal_media_source_missing');

                    return;
                }

                $this->deliverGeneratedAttachment($lockedMessage, $payment);
            });
    }

    private function deliverGeneratedAttachment(ConversationMessage $message, ConversationPayment $payment): void
    {
        $source = (string) ($message->payload['internal_media']['source'] ?? $message->payload['source'] ?? '');
        $payload = $message->payload ?? [];
        $internal = is_array($payload['internal_media'] ?? null) ? $payload['internal_media'] : [];
        $payload['internal_media'] = array_merge($internal, [
            'status' => 'pending',
            'source' => $source,
            'payment_id' => $payment->id,
            'attempts' => (int) ($internal['attempts'] ?? 0) + 1,
            'last_attempt_at' => now()->toISOString(),
        ]);
        $message->forceFill(['status' => 'pending', 'payload' => $payload])->save();

        try {
            $attachment = match ($source) {
                'payment_qr' => $this->createQrAttachment($message, $payment),
                'payment_receipt' => $this->createReceiptAttachment($message, $payment),
                default => throw new RuntimeException('Unsupported generated attachment source.'),
            };
        } catch (StorageQuotaExceededException) {
            $this->markInternalMediaFailure($message, 'quota_blocked', 'storage_quota_exceeded');

            return;
        } catch (Throwable $exception) {
            $this->markInternalMediaFailure($message, 'storage_failed', $exception::class);
            Log::warning('Generated attachment storage failed.', [
                'organization_id' => $message->organization_id,
                'message_id' => $message->id,
                'source' => $source,
                'exception' => $exception::class,
            ]);

            return;
        }

        $this->updateInternalMediaState($message, 'stored', ['attachment_id' => $attachment->id]);
        try {
            $response = $this->sendAttachmentThroughProvider(
                $payment->conversation()->firstOrFail(),
                $attachment,
                $source === 'payment_qr' ? 'QR Code PIX' : 'Comprovante de pagamento',
            );
        } catch (Throwable $exception) {
            $this->markInternalMediaFailure($message, 'provider_failed', $exception::class);

            return;
        }

        if (! ($response['ok'] ?? false)) {
            $this->messageService->markAsFailed($message, $response);
            $this->updateInternalMediaState($message, 'provider_failed', [
                'last_error_code' => 'provider_rejected',
                'last_error_at' => now()->toISOString(),
            ]);

            return;
        }

        $this->messageService->markAsSent($message, $response);
        $this->updateInternalMediaState($message, 'sent', ['sent_at' => now()->toISOString()]);
    }

    private function markInternalMediaFailure(ConversationMessage $message, string $status, string $errorCode): void
    {
        $this->messageService->markAsFailed($message, [
            'reason' => $errorCode,
            'recoverable' => true,
        ]);
        $this->updateInternalMediaState($message, $status, [
            'last_error_code' => $errorCode,
            'last_error_at' => now()->toISOString(),
        ]);
    }

    private function updateInternalMediaState(ConversationMessage $message, string $status, array $attributes = []): void
    {
        $message->refresh();
        $payload = $message->payload ?? [];
        $internal = is_array($payload['internal_media'] ?? null) ? $payload['internal_media'] : [];
        $internal = array_merge($internal, $attributes, ['status' => $status]);
        if ($status === 'sent') {
            unset($internal['last_error_code'], $internal['last_error_at']);
        }
        $payload['internal_media'] = $internal;
        $message->forceFill(['payload' => $payload])->save();
    }

    private function buildReceiptPdfBinary(ConversationPayment $payment): string
    {
        $payment->loadMissing(['conversation.contact', 'department', 'eventCart.event', 'eventCart.items.sector', 'eventCart.items.tables']);

        $lines = [
            'COMPROVANTE DE PAGAMENTO',
            '',
            'Status: Pago',
            'Departamento: '.$this->asciiReceiptValue($payment->department?->name),
            'Pedido: '.$this->asciiReceiptValue($payment->product_name ?: $payment->description),
            'Valor: '.BrazilianMoney::format((int) $payment->amount),
            'Data da confirmacao: '.($payment->paid_at?->format('d/m/Y H:i:s') ?? now()->format('d/m/Y H:i:s')),
            'Solicitante: '.$this->asciiReceiptValue($payment->payer_snapshot['payer_name'] ?? $payment->conversation?->contact?->name),
            'Telefone: '.$this->asciiReceiptValue($payment->payer_snapshot['phone'] ?? $payment->conversation?->contact?->phone),
            'E-mail: '.$this->asciiReceiptValue($payment->payer_snapshot['email'] ?? $payment->conversation?->contact?->email),
            'CPF: '.$this->asciiReceiptValue($payment->payer_snapshot['cpf'] ?? null),
            'Referencia: '.$this->asciiReceiptValue($payment->external_reference ?: $payment->provider_payment_id),
        ];

        if ($payment->eventCart) {
            array_splice($lines, 2, 0, [
                'Evento: '.$this->asciiReceiptValue($payment->eventCart->event?->name),
                'Data: '.($payment->eventCart->event?->starts_at?->format('d/m/Y H:i') ?? '-'),
                'Local: '.$this->asciiReceiptValue($payment->eventCart->event?->location),
                'Mesas:',
                ...$payment->eventCart->items->where('status', 'active')->map(fn ($item) => $this->asciiReceiptValue($item->sector?->name).': '.$item->tables->pluck('number')->implode(', '))->all(),
                'Quantidade total: '.$payment->eventCart->items->where('status', 'active')->sum('quantity'),
                '',
            ]);
        }

        if (! empty($payment->payer_snapshot['student_name'] ?? null)) {
            $lines[] = 'Aluno: '.$this->asciiReceiptValue($payment->payer_snapshot['student_name']);
        }

        if (! empty($payment->payer_snapshot['student_classroom'] ?? null)) {
            $lines[] = 'Turma: '.$this->asciiReceiptValue($payment->payer_snapshot['student_classroom']);
        }

        $wrappedLines = collect($lines)
            ->flatMap(fn (string $line) => $this->wrapReceiptLine($line))
            ->values()
            ->all();

        return $this->buildSimplePdfDocument($wrappedLines);
    }

    private function wrapReceiptLine(string $line, int $limit = 82): array
    {
        $normalized = $this->asciiReceiptValue($line);

        if ($normalized === '') {
            return [''];
        }

        return explode("\n", wordwrap($normalized, $limit, "\n", true));
    }

    private function asciiReceiptValue(?string $value): string
    {
        $normalized = trim((string) ($value ?? '-'));
        $ascii = Str::ascii($normalized);

        return $ascii !== '' ? $ascii : '-';
    }

    private function buildSimplePdfDocument(array $lines): string
    {
        $content = ['BT', '/F1 12 Tf', '50 790 Td'];

        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $content[] = '0 -16 Td';
            }

            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
            $content[] = '('.$escaped.') Tj';
        }

        $content[] = 'ET';
        $stream = implode("\n", $content)."\n";

        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[] = '<< /Type /Pages /Count 1 /Kids [3 0 R] >>';
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n".$xrefOffset."\n%%EOF";

        return $pdf;
    }

    private function resolveSelectedProduct(Conversation $conversation, string $body): ?DepartmentPaymentProduct
    {
        $conversation->loadMissing(['currentDepartment.paymentProducts']);
        $products = $conversation->currentDepartment?->paymentProducts
            ?->where('is_active', true)
            ->values();

        if (! $products || $products->isEmpty()) {
            return null;
        }

        if (ctype_digit($body)) {
            return $products->get(((int) $body) - 1);
        }

        $normalized = Str::lower(Str::ascii($body));

        return $products->first(function (DepartmentPaymentProduct $product) use ($normalized) {
            return in_array($normalized, [
                Str::lower(Str::ascii($product->name)),
                (string) $product->id,
            ], true);
        });
    }

    private function buildProductSelectionMessage(?Department $department): string
    {
        $products = $department?->paymentProducts()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get() ?? collect();

        $lines = [
            'Produtos disponiveis:',
            '',
        ];

        foreach ($products->values() as $index => $product) {
            $line = sprintf('%d. %s - %s', $index + 1, $product->name, BrazilianMoney::format((int) $product->amount));

            if (filled($product->description)) {
                $line .= ' | '.trim((string) $product->description);
            }

            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = 'Responda com o numero do produto desejado.';

        return implode("\n", $lines);
    }

    private function extractSavedCustomerData(?Contact $contact): ?array
    {
        if (! $contact || blank($contact->name) || blank($contact->email) || blank($contact->document)) {
            return null;
        }

        $cpf = preg_replace('/\D+/', '', (string) $contact->document) ?? '';

        if (! $this->isValidCpf($cpf)) {
            return null;
        }

        return [
            'payer_name' => $contact->name,
            'phone' => $contact->phone,
            'email' => Str::lower((string) $contact->email),
            'cpf' => $cpf,
            'related_to_student' => (bool) (($contact->metadata ?? [])['payment_related_to_student'] ?? false),
            'student_name' => $contact->student_name,
            'student_classroom' => ($contact->metadata ?? [])['payment_student_classroom'] ?? null,
        ];
    }

    private function normalizePhoneForPayment(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        if (strlen($digits) < 12 || strlen($digits) > 13) {
            return null;
        }

        if (! str_starts_with($digits, '55')) {
            return null;
        }

        return $digits;
    }

    private function normalizedCartItems(array $items): array
    {
        return collect($items)
            ->filter(fn ($item) => is_array($item) && (int) ($item['quantity'] ?? 0) > 0 && (int) ($item['unit_amount'] ?? 0) > 0)
            ->map(fn (array $item) => [
                'product_id' => $item['product_id'] ?? null,
                'name' => (string) ($item['name'] ?? 'Produto'),
                'description' => (string) ($item['description'] ?? ''),
                'unit_amount' => (int) $item['unit_amount'],
                'quantity' => (int) $item['quantity'],
                'amount' => (int) ($item['amount'] ?? ((int) $item['unit_amount'] * (int) $item['quantity'])),
                'requires_student_context' => (bool) ($item['requires_student_context'] ?? false),
                'event_sector_id' => $item['event_sector_id'] ?? null,
                'table_numbers' => $item['table_numbers'] ?? [],
            ])
            ->values()
            ->all();
    }

    private function eventCartItems(EventCart $cart): array
    {
        $cart->loadMissing(['event', 'items.sector', 'items.tables']);

        return $cart->items->where('status', 'active')->map(fn ($item) => [
            'product_id' => null,
            'name' => $cart->event->name.' - '.$item->sector->name.' (mesas '.$item->tables->pluck('number')->implode(', ').')',
            'description' => 'Mesas: '.$item->tables->pluck('number')->implode(', '),
            'unit_amount' => (int) $item->unit_amount,
            'quantity' => (int) $item->quantity,
            'amount' => (int) $item->subtotal,
            'requires_student_context' => false,
            'event_sector_id' => $item->sector_id,
            'table_numbers' => $item->tables->pluck('number')->all(),
        ])->values()->all();
    }

    private function nextEventCartPaymentReference(EventCart $cart): string
    {
        $metadata = $cart->metadata ?? [];
        $attempt = max(0, (int) ($metadata['payment_attempt_count'] ?? 0)) + 1;
        $metadata['payment_attempt_count'] = $attempt;
        $metadata['last_payment_attempt_at'] = now()->toISOString();
        $cart->forceFill(['metadata' => $metadata])->save();

        return $attempt === 1
            ? sprintf('event-cart-%d', $cart->id)
            : sprintf('event-cart-%d-attempt-%d', $cart->id, $attempt);
    }

    private function cartNeedsStudentContext(array $data): bool
    {
        return collect($this->normalizedCartItems($data['cart_items'] ?? []))
            ->contains(fn (array $item) => (bool) ($item['requires_student_context'] ?? false));
    }

    private function cartTotal(array $items): int
    {
        return (int) collect($items)->sum('amount');
    }

    private function buildCartSummary(array $items): string
    {
        $lines = ['Carrinho atual:'];

        foreach ($items as $item) {
            $lines[] = '- '.$item['name'].' x'.$item['quantity'].' = '.BrazilianMoney::format((int) $item['amount']);
        }

        $lines[] = 'Total: '.BrazilianMoney::format($this->cartTotal($items));

        return implode("\n", $lines);
    }

    private function buildChargeDescription(array $items): string
    {
        return collect($items)
            ->map(fn (array $item) => $item['name'].' x'.$item['quantity'])
            ->implode(', ');
    }

    private function buildExistingContactMessage(array $savedCustomer): string
    {
        $lines = [
            'Encontrei um cadastro anterior para este numero:',
            'Nome: '.($savedCustomer['payer_name'] ?? '-'),
        ];

        if (filled($savedCustomer['email'] ?? null)) {
            $lines[] = 'E-mail: '.$savedCustomer['email'];
        }

        if (filled($savedCustomer['phone'] ?? null)) {
            $lines[] = 'Telefone: '.$savedCustomer['phone'];
        }

        $lines[] = '';
        $lines[] = 'Se voce for a mesma pessoa, responda SIM.';
        $lines[] = 'Se deseja informar outro nome, responda NAO.';

        return implode("\n", $lines);
    }

    private function isValidCpf(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($c = 0; $c < $t; $c++) {
                $sum += ((int) $cpf[$c]) * (($t + 1) - $c);
            }

            $digit = ((10 * $sum) % 11) % 10;

            if ((int) $cpf[$t] !== $digit) {
                return false;
            }
        }

        return true;
    }

    private function formatCpf(string $cpf): string
    {
        $digits = preg_replace('/\D+/', '', $cpf) ?? '';

        if (strlen($digits) !== 11) {
            return $cpf;
        }

        return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $digits) ?: $cpf;
    }
}
