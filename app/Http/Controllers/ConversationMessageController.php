<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\MessageTemplate;
use App\Services\Events\EventSalesFlowService;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Payments\PaymentFlowService;
use App\Services\Templates\MessageTemplateService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\MessageVariableService;
use App\Services\WhatsApp\OutboundMessageRetryService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ConversationMessageController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly DepartmentHierarchyService $departmentHierarchyService,
        private readonly MessageService $messageService,
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly MessageVariableService $messageVariableService,
        private readonly OutboundMessageRetryService $outboundMessageRetryService,
        private readonly MessageTemplateService $messageTemplateService,
        private readonly PaymentFlowService $paymentFlowService,
        private readonly EventSalesFlowService $eventSalesFlowService,
        private readonly MessagingAccessPolicy $messagingAccess,
    ) {}

    public function latest(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->permissionService->canView($request->user(), $conversation), 403);

        $lastMessageId = max(0, $request->integer('after_id'));
        $watchIds = collect(explode(',', $request->string('watch_ids')->toString()))
            ->map(fn (string $id) => (int) trim($id))
            ->filter()
            ->take(50)
            ->values()
            ->all();

        $fullSync = $request->boolean('full_sync');
        $messages = $fullSync
            ? $this->departmentHierarchyService->visibleMessagesForConversation($conversation, $request->user(), 50)
            : $this->departmentHierarchyService->visibleMessagesAfterId($conversation, $request->user(), $lastMessageId);
        $hasMore = ! $fullSync && $messages->count() > 100;
        $messages = $messages->take(100);
        $watchedMessages = $this->departmentHierarchyService->visibleMessagesByIds($conversation, $request->user(), $watchIds);
        $request->validate(['watch_versions' => ['nullable', 'string', 'max:12000']]);
        $versions = json_decode((string) $request->input('watch_versions', '{}'), true);
        if (is_array($versions)) {
            $watchedMessages = $watchedMessages->filter(function ($message) use ($versions) {
                $known = $versions[$message->id] ?? null;

                return ! is_array($known) || ($known['status'] ?? null) !== $message->status
                    || ($known['updated_at'] ?? null) !== $message->updated_at?->toISOString();
            });
        }

        if (! $request->attributes->has('platform_view') && $messages->where('direction', 'inbound')->isNotEmpty()) {
            ConversationMessage::query()
                ->whereIn('id', $messages->where('direction', 'inbound')->pluck('id'))
                ->whereNull('read_at')
                ->update(['read_at' => now()]);

            $conversation->forceFill([
                'unread_count' => 0,
            ])->save();
        }

        $conversation->refresh()->load(['assignedUser', 'currentDepartment']);

        return response()->json([
            'full_sync' => $fullSync,
            'has_more' => $hasMore,
            'messages' => $messages->map(fn (ConversationMessage $message) => [
                'id' => $message->id,
                'status' => $message->status,
                'updated_at' => $message->updated_at?->toISOString(),
                'html' => $this->renderMessageHtml($request, $conversation, $message),
            ])->values(),
            'watched_messages' => $watchedMessages->map(fn (ConversationMessage $message) => [
                'id' => $message->id,
                'status' => $message->status,
                'updated_at' => $message->updated_at?->toISOString(),
                'html' => $this->renderMessageHtml($request, $conversation, $message),
            ])->values(),
            'last_message_id' => $messages->last()?->id ?? $lastMessageId,
            'conversation' => [
                'status' => $conversation->status,
                'unread_count' => $conversation->unread_count,
                'last_message_at' => $conversation->last_message_at?->format('d/m/Y H:i'),
                'assigned_user_id' => $conversation->assigned_user_id,
                'assigned_user_name' => $conversation->assignedUser?->name,
                'department_id' => $conversation->current_department_id,
                'department_name' => $conversation->currentDepartment?->name,
                'priority' => $conversation->priority,
                'first_response_due_at' => $conversation->first_response_due_at?->toISOString(),
                'resolution_due_at' => $conversation->resolution_due_at?->toISOString(),
                'breached_at' => $conversation->breached_at?->toISOString(),
            ],
        ]);
    }

    public function history(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->permissionService->canView($request->user(), $conversation), 403);

        $validated = $request->validate([
            'before_id' => ['required', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:10', 'max:50'],
        ]);
        $limit = (int) ($validated['limit'] ?? 40);
        $messages = $this->departmentHierarchyService->visibleMessagesBeforeId(
            $conversation,
            $request->user(),
            (int) $validated['before_id'],
            $limit + 1,
        );
        $hasMore = $messages->count() > $limit;
        if ($hasMore) {
            $messages = $messages->slice(1)->values();
        }

        return response()->json([
            'messages' => $messages->map(fn (ConversationMessage $message) => [
                'id' => (int) $message->id,
                'html' => $this->renderMessageHtml($request, $conversation, $message),
            ])->values(),
            'next_before_id' => $messages->first()?->id,
            'has_more' => $hasMore,
        ]);
    }

    public function store(Request $request, Conversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canReply($request->user(), $conversation), 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'message_template_id' => ['nullable', 'integer'],
            'reply_to_message_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $commandResponse = $this->handleConversationCommand($request, $conversation, (string) $validated['body']);
        if ($commandResponse) {
            return $commandResponse;
        }

        $this->claimQueuedConversationOnReply($request, $conversation);
        $replyTo = $this->resolveReplyToMessage($request, $conversation, $validated['reply_to_message_id'] ?? null);

        $conversation->loadMissing(['contact', 'whatsappInstance']);
        if ($conversation->origin === 'internal_portal' && $request->user()) {
            $message = $this->createInternalPortalMessage($conversation, $request, $validated['body'], $replyTo);
            $this->recordManualTemplateUsage($conversation, $message, $request, $validated['message_template_id'] ?? null);

            return $this->messageResponse(
                $request,
                $conversation,
                $message,
                true,
                $conversation->requester_user_id === $request->user()->id
                    ? 'Solicitação atualizada com sucesso.'
                    : 'Resposta interna enviada com sucesso.'
            );
        }

        $outboundBody = $this->formatOutboundBodyWithAttendantName(
            $request,
            $conversation,
            $this->messageVariableService->render($validated['body'], $conversation, $request->user())
        );
        $message = DB::transaction(function () use ($conversation, $request, $outboundBody, $replyTo) {
            $message = $this->messageService->createOutboundMessage($conversation, $request->user(), $outboundBody, $replyTo);
            $this->recordSendEvent($conversation, $message);

            return $message;
        });
        $this->recordManualTemplateUsage($conversation, $message, $request, $validated['message_template_id'] ?? null);

        return $this->attemptSendMessage($request, $conversation, $message, false);
    }

    public function storeAttachment(Request $request, Conversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canReply($request->user(), $conversation), 403);

        if ($request->hasFile('attachment') && $request->hasFile('attachments')) {
            throw ValidationException::withMessages([
                'attachments' => ['Envie o campo unitario ou o lote de anexos, nunca os dois na mesma requisicao.'],
            ]);
        }

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:4000'],
            'attachment' => ['nullable', 'required_without:attachments', 'file', 'max:'.$this->attachmentService->maximumUploadKilobytes()],
            'attachments' => ['nullable', 'required_without:attachment', 'array', 'min:1', 'max:'.$this->attachmentService->maximumBatchFiles()],
            'attachments.*' => ['file', 'max:'.$this->attachmentService->maximumUploadKilobytes()],
            'message_template_id' => ['nullable', 'integer'],
            'reply_to_message_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $isBatch = isset($validated['attachments']);
        $files = $isBatch ? array_values($validated['attachments']) : [$validated['attachment']];
        $totalBytes = 0;
        foreach ($files as $index => $file) {
            $validationKey = $isBatch ? 'attachments.'.$index : 'attachment';
            $this->attachmentService->validateUploadedAttachment($file, $validationKey);
            $totalBytes += (int) $file->getSize();
        }
        if ($isBatch && $totalBytes > $this->attachmentService->maximumBatchBytes()) {
            throw ValidationException::withMessages([
                'attachments' => ['O tamanho total dos anexos excede o limite configurado para o lote.'],
            ]);
        }

        $conversation->loadMissing(['contact', 'whatsappInstance']);
        $replyTo = $this->resolveReplyToMessage($request, $conversation, $validated['reply_to_message_id'] ?? null);
        $caption = filled($validated['body'] ?? null)
            ? $this->formatOutboundBodyWithAttendantName(
                $request,
                $conversation,
                $this->messageVariableService->render((string) $validated['body'], $conversation, $request->user())
            )
            : null;

        if ($isBatch) {
            return $this->storeAttachmentBatch(
                $request,
                $conversation,
                $files,
                $caption,
                $validated['message_template_id'] ?? null,
                $replyTo,
            );
        }

        $file = $validated['attachment'];
        $storageUuid = $this->attachmentService->reserveQuota((int) $conversation->organization_id, (int) $file->getSize());
        $storedAttachment = null;
        $message = null;
        try {
            [$message, $storedAttachment] = DB::transaction(function () use ($conversation, $request, $caption, $validated, $storageUuid, $replyTo, &$storedAttachment) {
                $this->claimQueuedConversationOnReply($request, $conversation);

                $message = $this->messageService->createOutboundMediaMessage(
                    $conversation,
                    $request->user(),
                    $caption,
                    'document',
                    'application/octet-stream',
                    $replyTo,
                );

                $fileAttributes = $this->attachmentService->storeUploadedAttachment(
                    $conversation,
                    $message,
                    $validated['attachment'],
                    'attachment',
                    $storageUuid
                );
                $storedAttachment = $fileAttributes;

                $message->forceFill([
                    'message_type' => $fileAttributes['media_type'],
                    'media_mime_type' => $fileAttributes['mime_type'],
                    'body' => $caption,
                ])->save();

                $attachment = $this->attachmentService->createAttachmentRecord($message, $fileAttributes);

                $this->recordSendEvent($conversation, $message);

                return [$message, $attachment];
            });
        } catch (Throwable $exception) {
            $compensated = true;
            if (is_array($storedAttachment)) {
                $compensated = $this->attachmentService->compensateStoredAttachment($storedAttachment, (int) $conversation->organization_id, (int) ($message->id ?? 0));
            }
            if ($compensated) {
                $this->attachmentService->releaseQuota((int) $conversation->organization_id, (int) $file->getSize());
            }
            throw $exception;
        }

        $message->load('attachments');
        $this->recordManualTemplateUsage($conversation, $message, $request, $validated['message_template_id'] ?? null);

        return $this->attemptSendMessage($request, $conversation, $message, false, $storedAttachment);
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    private function storeAttachmentBatch(
        Request $request,
        Conversation $conversation,
        array $files,
        ?string $caption,
        mixed $templateId,
        ?ConversationMessage $replyTo,
    ): JsonResponse|RedirectResponse {
        $this->claimQueuedConversationOnReply($request, $conversation);
        if ($this->shouldSendRealMessage($conversation)) {
            abort_unless(
                $conversation->whatsappInstance
                && $conversation->whatsappInstance->organization_id === $conversation->organization_id
                && $this->messagingAccess->allows($conversation->whatsappInstance),
                403,
                'Atendimento ou canal indisponivel na licenca.'
            );
        }

        $batchId = (string) Str::uuid();
        $batchBytes = array_sum(array_map(fn (UploadedFile $file): int => (int) $file->getSize(), $files));
        $storageUuid = $this->attachmentService->reserveQuota((int) $conversation->organization_id, $batchBytes);
        $remainingReservation = $batchBytes;
        $results = [];
        $total = count($files);

        try {
            foreach ($files as $index => $file) {
                try {
                    [$message, $attachment] = $this->persistOutboundAttachment(
                        $request,
                        $conversation,
                        $file,
                        $index === 0 ? $caption : null,
                        [
                            'id' => $batchId,
                            'index' => $index,
                            'position' => $index + 1,
                            'count' => $total,
                        ],
                        'attachments.'.$index,
                        $storageUuid,
                        $index === 0 ? $replyTo : null,
                    );
                } catch (Throwable $exception) {
                    $remainingReservation -= (int) $file->getSize();
                    Log::warning('Attachment batch item could not be persisted.', [
                        'organization_id' => $conversation->organization_id,
                        'conversation_id' => $conversation->id,
                        'batch_id' => $batchId,
                        'batch_index' => $index,
                        'exception' => $exception::class,
                    ]);
                    $results[] = [
                        'index' => $index,
                        'name' => $file->getClientOriginalName(),
                        'persisted' => false,
                        'success' => false,
                        'feedback' => 'Nao foi possivel armazenar este anexo.',
                        'message' => null,
                    ];

                    continue;
                }

                $remainingReservation -= (int) $file->getSize();

                if ($index === 0) {
                    $this->recordManualTemplateUsage($conversation, $message, $request, $templateId);
                }

                $sendResponse = $this->attemptSendMessage($request, $conversation, $message, false, $attachment);
                $message->refresh()->load(['senderUser', 'attachments', 'replyToMessage.senderUser', 'replyToMessage.conversation.contact']);
                $responseData = $sendResponse instanceof JsonResponse ? $sendResponse->getData(true) : [];
                $success = $message->status !== 'failed';
                $results[] = [
                    'index' => $index,
                    'name' => $file->getClientOriginalName(),
                    'persisted' => true,
                    'success' => $success,
                    'feedback' => $responseData['feedback'] ?? ($success ? 'Anexo processado.' : 'Falha no envio do anexo.'),
                    'message' => [
                        'id' => $message->id,
                        'status' => $message->status,
                        'updated_at' => $message->updated_at?->toISOString(),
                        'html' => $this->renderMessageHtml($request, $conversation, $message),
                    ],
                ];
            }
        } finally {
            if ($remainingReservation > 0) {
                $this->attachmentService->releaseQuota((int) $conversation->organization_id, $remainingReservation);
            }
        }

        $succeeded = collect($results)->where('success', true)->count();
        $failed = $total - $succeeded;
        $conversation->refresh();
        $queued = config('event_engine.enabled') && $this->shouldSendRealMessage($conversation);
        $feedback = $failed === 0
            ? ($queued
                ? $total.' anexos em envio.'
                : $total.' anexos enviados com sucesso.')
            : $succeeded.' de '.$total.' anexos processados; '.$failed.' falharam. Use Reenviar apenas nas mensagens com falha.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => $failed === 0,
                'partial' => $succeeded > 0 && $failed > 0,
                'batch_id' => $batchId,
                'feedback' => $feedback,
                'results' => $results,
                'conversation' => [
                    'status' => $conversation->status,
                    'last_message_at' => $conversation->last_message_at?->format('d/m/Y H:i'),
                ],
            ], $failed === 0 ? 200 : ($succeeded > 0 ? 207 : 422));
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with($failed === 0 ? 'success' : 'error', $feedback);
    }

    /**
     * @param  array<string, mixed>|null  $batch
     * @return array{0:ConversationMessage,1:ConversationAttachment}
     */
    private function persistOutboundAttachment(
        Request $request,
        Conversation $conversation,
        UploadedFile $file,
        ?string $caption,
        ?array $batch = null,
        string $validationKey = 'attachment',
        ?string $storageUuid = null,
        ?ConversationMessage $replyTo = null,
    ): array {
        $storedAttributes = null;
        try {
            return DB::transaction(function () use ($request, $conversation, $file, $caption, $batch, $validationKey, $storageUuid, $replyTo, &$storedAttributes) {
                $this->claimQueuedConversationOnReply($request, $conversation);

                $message = $this->messageService->createOutboundMediaMessage(
                    $conversation,
                    $request->user(),
                    $caption,
                    'document',
                    'application/octet-stream',
                    $replyTo,
                );
                if ($batch !== null) {
                    $message->forceFill([
                        'payload' => array_merge($message->payload ?? [], ['attachment_batch' => $batch]),
                    ])->save();
                }

                $fileAttributes = $this->attachmentService->storeUploadedAttachment(
                    $conversation,
                    $message,
                    $file,
                    $validationKey,
                    $storageUuid
                );
                $storedAttributes = $fileAttributes;
                $message->forceFill([
                    'message_type' => $fileAttributes['media_type'],
                    'media_mime_type' => $fileAttributes['mime_type'],
                    'body' => $caption,
                ])->save();
                $attachment = $this->attachmentService->createAttachmentRecord($message, $fileAttributes);
                $this->recordSendEvent($conversation, $message);

                return [$message, $attachment];
            });
        } catch (Throwable $exception) {
            $compensated = true;
            if (is_array($storedAttributes)) {
                $compensated = $this->attachmentService->compensateStoredAttachment($storedAttributes, (int) $conversation->organization_id, (int) ($message->id ?? 0));
            }
            if ($compensated) {
                $this->attachmentService->releaseQuota((int) $conversation->organization_id, (int) $file->getSize());
            }
            throw $exception;
        }
    }

    public function retry(Request $request, Conversation $conversation, ConversationMessage $message): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canReply($request->user(), $conversation), 403);
        abort_unless(
            $message->conversation_id === $conversation->id
            && $message->organization_id === $conversation->organization_id
            && $message->direction === 'outbound'
            && $message->status === 'failed',
            404
        );

        if (is_array($message->payload['internal_media'] ?? null)) {
            $this->paymentFlowService->retryGeneratedAttachment($message);
            $message->refresh()->load(['senderUser', 'attachments', 'replyToMessage.senderUser', 'replyToMessage.conversation.contact']);
            $this->registerEvent($conversation, $request, 'message.retry', 'Nova tentativa do arquivo gerado pela plataforma.', $message);

            return $this->messageResponse(
                $request,
                $conversation,
                $message,
                $message->status === 'sent',
                $message->status === 'sent'
                    ? 'Arquivo gerado e enviado com sucesso.'
                    : 'O arquivo permanece pendente e poderá ser tentado novamente.',
            );
        }

        $conversation->loadMissing(['contact', 'whatsappInstance']);
        DB::transaction(function () use ($conversation, $message) {
            $this->messageService->markAsPendingRetry($message);
            $this->recordSendEvent($conversation, $message);
        });
        $this->registerEvent($conversation, $request, 'message.retry', 'Reenvio de mensagem solicitado pelo atendente.', $message);

        return $this->attemptSendMessage($request, $conversation, $message, true);
    }

    public function update(Request $request, Conversation $conversation, ConversationMessage $message): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canManageMessage($request->user(), $conversation, $message), 403);
        abort_unless($message->canBeEditedFromPanel(), 422, 'Apenas mensagens pendentes ou com falha podem ser editadas.');

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
        ]);

        $body = trim((string) $validated['body']);
        abort_if($body === '', 422, 'Informe o texto da mensagem.');

        $message->forceFill([
            'original_body' => $message->original_body ?: $message->body,
            'body' => $body,
            'edited_at' => now(),
            'edited_by' => $request->user()?->id,
            'payload' => array_merge($message->payload ?? [], [
                'panel_edited' => true,
                'panel_edited_at' => now()->toISOString(),
            ]),
        ])->save();

        $this->refreshConversationSummary($conversation);

        $this->registerEvent($conversation, $request, 'message.edited', 'Mensagem ajustada pelo painel antes do envio.', $message);

        return $this->messageResponse(
            $request,
            $conversation,
            $message,
            true,
            'Mensagem atualizada no painel.'
        );
    }

    public function destroy(Request $request, Conversation $conversation, ConversationMessage $message): JsonResponse|RedirectResponse
    {
        abort_unless($this->permissionService->canManageMessage($request->user(), $conversation, $message), 403);
        abort_unless($message->canBeDeletedFromPanel(), 422, 'Apenas mensagens pendentes ou com falha podem ser removidas.');

        $message->forceFill([
            'original_body' => $message->original_body ?: $message->body,
            'body' => null,
            'deleted_at' => now(),
            'deleted_by' => $request->user()?->id,
            'payload' => array_merge($message->payload ?? [], [
                'panel_deleted' => true,
                'panel_deleted_at' => now()->toISOString(),
            ]),
        ])->save();

        $this->refreshConversationSummary($conversation);

        $this->registerEvent($conversation, $request, 'message.deleted', 'Mensagem removida do painel antes do envio.', $message);

        return $this->messageResponse(
            $request,
            $conversation,
            $message,
            true,
            'Mensagem removida do painel.'
        );
    }

    private function recordSendEvent(Conversation $conversation, ConversationMessage $message): void
    {
        if (config('event_engine.enabled') && $this->shouldSendRealMessage($conversation)) {
            abort_unless($conversation->whatsappInstance && $this->messagingAccess->allows($conversation->whatsappInstance), 403, 'Atendimento ou canal indisponivel na licenca.');
            $message->update(['sent_at' => null]);
            app(DomainEventBus::class)->record($conversation->organization_id, $conversation->id,
                'message.send_requested', ['message_id' => $message->id], 'send:'.$message->id.':'.($message->payload['retry_count'] ?? 0));
        }
    }

    private function attemptSendMessage(
        Request $request,
        Conversation $conversation,
        ConversationMessage $message,
        bool $isRetry,
        ?ConversationAttachment $attachment = null
    ): JsonResponse|RedirectResponse {
        if ($this->shouldSendRealMessage($conversation)) {
            abort_unless($conversation->whatsappInstance
                && $conversation->whatsappInstance->organization_id === $conversation->organization_id
                && $this->messagingAccess->allows($conversation->whatsappInstance), 403, 'Atendimento ou canal indisponivel na licenca.');
            if (config('event_engine.enabled')) {
                $this->updateConversationAfterOutboundMessage($conversation, $message);

                return $this->messageResponse(
                    $request,
                    $conversation,
                    $message,
                    true,
                    $message->message_type === 'text'
                        ? 'Mensagem em envio.'
                        : 'Anexo em envio.'
                );
            }
            $providerLabel = $conversation->whatsappInstance?->isCloudApiProvider()
                ? 'WhatsApp Cloud API'
                : 'Evolution Go';

            try {
                $response = $this->sendThroughProvider($conversation, $message, $attachment);

                if (! $response['ok']) {
                    $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                        $message->message_type === 'text'
                            ? 'O provider WhatsApp retornou erro ao enviar a mensagem.'
                            : 'O provider WhatsApp retornou erro ao enviar o anexo.',
                        $response['status'] ?? null,
                        $response['body'] ?? null
                    );
                    $this->messageService->markAsFailed($message, $errorPayload);
                    $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload);
                    $this->registerEvent($conversation, $request, 'message.failed', 'Falha no envio da mensagem pelo provider '.$providerLabel.'.', $message);

                    return $this->messageResponse(
                        $request,
                        $conversation,
                        $message,
                        false,
                        $this->providerFailureFeedback($message, $isRetry)
                    );
                }

                $this->messageService->markAsSent($message, $response);
                $this->registerEvent($conversation, $request, 'message.sent', 'Mensagem enviada pelo provider '.$providerLabel.'.', $message);
                $this->updateConversationAfterOutboundMessage($conversation, $message);

                return $this->messageResponse(
                    $request,
                    $conversation,
                    $message,
                    true,
                    $this->providerSuccessFeedback($message, $isRetry)
                );
            } catch (Throwable $exception) {
                Log::warning('WhatsApp outbound send failed.', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                    'provider' => $conversation->whatsappInstance?->provider,
                    'message_type' => $message->message_type,
                    'exception' => $exception::class,
                ]);

                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    $message->message_type === 'text'
                        ? 'Falha inesperada ao chamar o provider WhatsApp.'
                        : 'Falha inesperada ao enviar o anexo pelo provider WhatsApp.'
                );
                $this->messageService->markAsFailed($message, $errorPayload);
                $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload);
                $this->registerEvent($conversation, $request, 'message.failed', 'Falha inesperada no envio pelo provider '.$providerLabel.'.', $message);

                return $this->messageResponse(
                    $request,
                    $conversation,
                    $message,
                    false,
                    $this->unexpectedFailureFeedback($message, $isRetry)
                );
            }
        }

        if (! $this->canFallbackToSimulatedSend()) {
            $this->messageService->markAsFailed($message, $this->evolutionGoService->sanitizedErrorPayload(
                'Não há instância ativa associada a esta conversa.'
            ));
            $this->registerEvent($conversation, $request, 'message.failed', 'Mensagem não enviada: conversa sem instância WhatsApp ativa.', $message);

            return $this->messageResponse(
                $request,
                $conversation,
                $message,
                false,
                $message->message_type === 'text'
                    ? ($isRetry
                        ? 'Esta conversa não possui uma instância WhatsApp ativa para reenvio.'
                        : 'Esta conversa não possui uma instância WhatsApp ativa para envio.')
                    : ($isRetry
                        ? 'Esta conversa não possui uma instância WhatsApp ativa para reenviar o anexo.'
                        : 'Esta conversa não possui uma instância WhatsApp ativa para enviar o anexo.')
            );
        }

        $this->messageService->markAsSentSimulated($message);
        $this->registerEvent($conversation, $request, 'message.sent', 'Mensagem simulada salva pelo painel.', $message);
        $this->updateConversationAfterOutboundMessage($conversation, $message);

        return $this->messageResponse(
            $request,
            $conversation,
            $message,
            true,
            $isRetry ? 'Mensagem reenviada em modo simulado.' : 'Mensagem simulada salva com sucesso.'
        );
    }

    private function registerEvent(Conversation $conversation, Request $request, string $type, string $description, ConversationMessage $message): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => $type,
            'description' => $description,
            'metadata' => [
                'message_id' => $message->id,
            ],
        ]);
    }

    private function recordManualTemplateUsage(Conversation $conversation, ConversationMessage $message, Request $request, mixed $templateId): void
    {
        if (! $templateId) {
            return;
        }

        $template = MessageTemplate::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('channel', MessageTemplate::CHANNEL_WHATSAPP)
            ->where('is_active', true)
            ->where(function ($query) use ($conversation) {
                $query->whereNull('department_id')
                    ->orWhere('department_id', $conversation->current_department_id);
            })
            ->find($templateId);

        if (! $template) {
            return;
        }

        $this->messageTemplateService->recordUsage(
            template: $template,
            organizationId: $conversation->organization_id,
            channel: MessageTemplate::CHANNEL_WHATSAPP,
            purpose: 'manual_chat',
            recipient: $conversation->contact?->phone,
            conversation: $conversation,
            conversationMessage: $message,
            user: $request->user(),
        );

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'message.template_used',
            'description' => 'Template de mensagem usado no chat: '.$template->name.'.',
            'metadata' => [
                'message_id' => $message->id,
                'message_template_id' => $template->id,
            ],
        ]);
    }

    private function shouldSendRealMessage(Conversation $conversation): bool
    {
        $instance = $conversation->whatsappInstance;

        if (! $instance) {
            return false;
        }

        return $instance->canSendOutboundMessages();
    }

    private function canFallbackToSimulatedSend(): bool
    {
        return app()->environment('local') || app()->runningUnitTests();
    }

    private function updateConversationAfterOutboundMessage(Conversation $conversation, $message): void
    {
        $message->refresh();
        $attachmentLabel = $message->attachments()->first()?->display_name;
        $lastMessage = $message->body;

        if (blank($lastMessage) && $attachmentLabel) {
            $lastMessage = sprintf('[%s] %s', $message->message_type, $attachmentLabel);
        }

        $conversation->forceFill([
            'last_message' => $lastMessage,
            'last_message_at' => now(),
            'status' => $conversation->status === 'waiting' ? 'open' : $conversation->status,
            'first_response_at' => $conversation->first_response_at ?: now(),
        ])->save();
    }

    private function createInternalPortalMessage(
        Conversation $conversation,
        Request $request,
        string $body,
        ?ConversationMessage $replyTo = null,
    ): ConversationMessage {
        $isRequester = $conversation->requester_user_id === $request->user()?->id;
        $messageBody = $isRequester
            ? trim($body)
            : $this->formatOutboundBodyWithAttendantName(
                $request,
                $conversation,
                $this->messageVariableService->render($body, $conversation, $request->user())
            );

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => null,
            'reply_to_message_id' => $replyTo?->id,
            'direction' => $isRequester ? 'inbound' : 'outbound',
            'sender_type' => $isRequester ? 'requester' : 'attendant',
            'sender_user_id' => $request->user()?->id,
            'message_type' => 'text',
            'body' => $messageBody,
            'status' => $isRequester ? 'received' : 'sent_simulated',
            'payload' => [
                'source' => 'internal_portal',
                'reply_context' => $replyTo ? [
                    'message_id' => $replyTo->id,
                    'label' => $replyTo->direction === 'inbound'
                        ? ($replyTo->senderUser?->name ?: 'Solicitante')
                        : ($replyTo->senderUser?->name ?: 'Atendente'),
                    'body' => Str::limit($replyTo->displayBody(), 500),
                    'message_type' => $replyTo->message_type,
                ] : null,
            ],
            'received_at' => $isRequester ? now() : null,
            'sent_at' => $isRequester ? null : now(),
        ]);

        $conversation->forceFill([
            'last_message' => $messageBody,
            'last_message_at' => now(),
            'status' => $conversation->status === 'waiting' ? 'open' : $conversation->status,
            'unread_count' => $isRequester ? ($conversation->unread_count + 1) : $conversation->unread_count,
            'first_response_at' => (! $isRequester && ! $conversation->first_response_at) ? now() : $conversation->first_response_at,
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()?->id,
            'event_type' => $isRequester ? 'message.received' : 'message.sent',
            'description' => $isRequester
                ? 'Nova mensagem interna do solicitante.'
                : 'Resposta interna enviada pelo portal.',
            'metadata' => [
                'message_id' => $message->id,
                'source' => 'internal_portal',
            ],
        ]);

        return $message->refresh()->load(['senderUser', 'attachments', 'replyToMessage.senderUser', 'replyToMessage.conversation.contact']);
    }

    private function formatOutboundBodyWithAttendantName(Request $request, Conversation $conversation, string $body): string
    {
        $conversation->loadMissing('currentDepartment');
        $user = $request->user();
        $attendantName = trim((string) ($request->user()?->name ?? 'Atendente'));
        $departmentName = trim((string) ($conversation->currentDepartment?->name ?? ''));
        $shouldShowAttendantName = $user?->show_attendant_name_on_messages;

        if ($shouldShowAttendantName === null) {
            $shouldShowAttendantName = (bool) ($conversation->currentDepartment?->show_attendant_name_on_messages ?? true);
        }

        $label = $shouldShowAttendantName
            ? ($departmentName !== '' ? $attendantName.' - '.$departmentName : $attendantName)
            : $departmentName;

        if ($label === '') {
            return trim($body);
        }

        return sprintf('*%s* - %s', $label, trim($body));
    }

    private function messageResponse(
        Request $request,
        Conversation $conversation,
        ConversationMessage $message,
        bool $success,
        string $feedback
    ): JsonResponse|RedirectResponse {
        $message->refresh()->load(['senderUser', 'attachments', 'replyToMessage.senderUser', 'replyToMessage.conversation.contact']);
        $conversation->refresh();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => $success,
                'feedback' => $feedback,
                'message' => [
                    'id' => $message->id,
                    'status' => $message->status,
                    'updated_at' => $message->updated_at?->toISOString(),
                    'html' => $this->renderMessageHtml($request, $conversation, $message),
                ],
                'conversation' => [
                    'status' => $conversation->status,
                    'last_message_at' => $conversation->last_message_at?->format('d/m/Y H:i'),
                ],
            ], $success ? 200 : 422);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with($success ? 'success' : 'error', $feedback);
    }

    private function renderMessageHtml(Request $request, Conversation $conversation, ConversationMessage $message): string
    {
        $message->loadMissing([
            'senderUser',
            'attachments.transcription',
            'replyToMessage.senderUser',
            'replyToMessage.conversation.contact',
            'replyToMessage.attachments',
        ]);
        $canManageMessage = $this->permissionService->canManageMessage($request->user(), $conversation, $message);
        $canReply = $this->permissionService->canReply($request->user(), $conversation);
        if ($request->attributes->has('embed_grant')) {
            $permissions = $request->attributes->get('embed_grant')->identity->application->permissions ?? [];
            $canReply = $canReply && in_array('reply', $permissions, true);
        }

        return view($request->attributes->has('embed_grant') ? 'embed.message' : 'conversations.partials.message-bubble', [
            'message' => $message,
            'canReply' => $canReply,
            'canEditMessage' => $canManageMessage && $message->canBeEditedFromPanel(),
            'canDeleteMessage' => $canManageMessage && $message->canBeDeletedFromPanel(),
        ])->render();
    }

    private function resolveReplyToMessage(
        Request $request,
        Conversation $conversation,
        mixed $messageId,
    ): ?ConversationMessage {
        if (! $messageId) {
            return null;
        }

        $message = $this->departmentHierarchyService
            ->visibleMessagesByIds($conversation, $request->user(), [(int) $messageId])
            ->first();

        if (! $message) {
            throw ValidationException::withMessages([
                'reply_to_message_id' => ['A mensagem citada não pertence a este atendimento ou não está visível para você.'],
            ]);
        }
        if (! $conversation->isInternalPortal() && blank($message->external_message_id)) {
            throw ValidationException::withMessages([
                'reply_to_message_id' => ['Aguarde a confirmação do WhatsApp antes de citar esta mensagem.'],
            ]);
        }

        return $message;
    }

    private function handleConversationCommand(
        Request $request,
        Conversation $conversation,
        string $body
    ): JsonResponse|RedirectResponse|null {
        $normalized = Str::lower(Str::ascii(trim($body)));
        abort_if($request->attributes->has('embed_grant') && in_array($normalized,
            ['/cobrar', '/cancelarcobranca', '/vendermesas', '/venderevento'], true), 403,
            'Comandos comerciais não estão disponíveis na Central incorporada.');

        if (in_array($normalized, ['/vendermesas', '/venderevento'], true)) {
            abort_unless(
                $conversation->currentDepartment?->event_table_sales_enabled
                && $request->user()?->canSellEventTables($conversation->current_department_id),
                403
            );
        }

        try {
            if ($normalized === '/cobrar') {
                $feedback = $this->paymentFlowService->startFlow(
                    $conversation,
                    $request->user(),
                    $this->paymentFlowService->isFlowActive($conversation)
                );
                $message = $conversation->messages()->latest('id')->firstOrFail();

                return $this->messageResponse($request, $conversation, $message, true, $feedback);
            }

            if (in_array($normalized, ['/vendermesas', '/venderevento'], true)) {
                $feedback = $this->eventSalesFlowService->start($conversation, $request->user(), true);
                $message = $conversation->messages()->latest('id')->firstOrFail();

                return $this->messageResponse($request, $conversation, $message, true, $feedback);
            }

            if ($normalized === '/cancelarcobranca') {
                $feedback = $this->paymentFlowService->cancelFlow($conversation);
                $message = $conversation->messages()->latest('id')->firstOrFail();

                return $this->messageResponse($request, $conversation, $message, true, $feedback);
            }
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'feedback' => $exception->getMessage(),
                ], 422);
            }

            return redirect()
                ->route('conversations.show', $conversation)
                ->with('error', $exception->getMessage());
        }

        return null;
    }

    private function refreshConversationSummary(Conversation $conversation): void
    {
        $lastVisibleMessage = ConversationMessage::query()
            ->with('attachments')
            ->where('conversation_id', $conversation->id)
            ->whereNull('deleted_at')
            ->latest('id')
            ->first();

        if (! $lastVisibleMessage) {
            $conversation->forceFill([
                'last_message' => null,
                'last_message_at' => null,
            ])->save();

            return;
        }

        $attachmentLabel = $lastVisibleMessage->attachments->first()?->display_name;
        $lastMessage = $lastVisibleMessage->body;

        if (blank($lastMessage) && $attachmentLabel) {
            $lastMessage = sprintf('[%s] %s', $lastVisibleMessage->message_type, $attachmentLabel);
        }

        $conversation->forceFill([
            'last_message' => $lastMessage,
            'last_message_at' => $lastVisibleMessage->received_at
                ?? $lastVisibleMessage->sent_at
                ?? $lastVisibleMessage->created_at,
        ])->save();
    }

    private function claimQueuedConversationOnReply(Request $request, Conversation $conversation): void
    {
        $user = $request->user();

        if (! $user) {
            return;
        }

        if (
            $conversation->origin === 'internal_portal'
            && $conversation->requester_user_id === $user->id
        ) {
            return;
        }

        if ($conversation->assigned_user_id !== null || $conversation->status !== 'waiting') {
            return;
        }

        $claimedAt = now();
        $claimed = DB::transaction(function () use ($conversation, $user, $claimedAt): bool {
            $updated = Conversation::query()
                ->whereKey($conversation->id)
                ->where('organization_id', $conversation->organization_id)
                ->where('current_department_id', $conversation->current_department_id)
                ->where('status', 'waiting')
                ->whereNull('assigned_user_id')
                ->update([
                    'assigned_user_id' => $user->id,
                    'assigned_at' => $claimedAt,
                    'status' => 'open',
                    'updated_at' => $claimedAt,
                ]);

            if ($updated !== 1) {
                return false;
            }

            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $conversation->current_department_id,
                'user_id' => $user->id,
                'event_type' => 'conversation.assigned',
                'description' => 'Atendimento assumido automaticamente na primeira resposta.',
                'to_user_id' => $user->id,
                'metadata' => [
                    'source' => 'first_reply',
                ],
            ]);

            return true;
        });

        $conversation->refresh();

        if (! $claimed && $conversation->assigned_user_id !== $user->id) {
            abort(409, 'Este atendimento acabou de ser assumido por outro usuario. Atualize a pagina.');
        }
    }

    private function sendThroughProvider(
        Conversation $conversation,
        ConversationMessage $message,
        ?ConversationAttachment $attachment = null
    ): array {
        $instance = $conversation->whatsappInstance;

        if (! $instance) {
            throw new RuntimeException('Conversa sem instancia WhatsApp associada.');
        }

        if ($message->message_type === 'text') {
            $replyParticipant = data_get($message->payload, 'reply_context.participant');
            $replyBody = data_get($message->payload, 'reply_context.body');

            return $instance->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $message->contact_phone),
                    (string) $message->body,
                    $message->reply_to_external_message_id,
                )
                : $this->evolutionGoService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $message->contact_phone),
                    (string) $message->body,
                    $message->reply_to_external_message_id,
                    $replyParticipant,
                    $replyBody,
                );
        }

        $attachment ??= $this->attachmentService->resolveAttachmentOrFail($message);

        return $instance->isCloudApiProvider()
            ? $this->whatsAppCloudApiService->sendAttachment(
                $instance,
                (string) ($conversation->contact?->phone ?? $message->contact_phone),
                $attachment,
                $message->body,
                $message->reply_to_external_message_id,
            )
            : $this->evolutionGoService->sendAttachment(
                $instance,
                (string) ($conversation->contact?->phone ?? $message->contact_phone),
                $attachment,
                $message->body,
                $message->reply_to_external_message_id,
                data_get($message->payload, 'reply_context.participant'),
                data_get($message->payload, 'reply_context.body'),
            );
    }

    private function unexpectedFailureFeedback(ConversationMessage $message, bool $isRetry): string
    {
        if ($message->message_type === 'text') {
            return $isRetry
                ? 'Não foi possível reenviar a mensagem pelo WhatsApp agora. Tente novamente em alguns instantes.'
                : 'Não foi possível enviar a mensagem pelo WhatsApp agora. Tente novamente em alguns instantes.';
        }

        return $isRetry
            ? 'Não foi possível reenviar o anexo pelo WhatsApp agora. Tente novamente em alguns instantes.'
            : 'Não foi possível enviar o anexo pelo WhatsApp agora. Tente novamente em alguns instantes.';
    }

    private function providerFailureFeedback(ConversationMessage $message, bool $isRetry): string
    {
        if ($message->message_type === 'text') {
            return $isRetry
                ? 'Não foi possível reenviar a mensagem pelo WhatsApp. Confira a instância e tente novamente.'
                : 'Não foi possível enviar a mensagem pelo WhatsApp. Confira a instância e tente novamente.';
        }

        return $isRetry
            ? 'Não foi possível reenviar o anexo pelo WhatsApp. Confira a instância e tente novamente.'
            : 'Não foi possível enviar o anexo pelo WhatsApp. Confira a instância e tente novamente.';
    }

    private function providerSuccessFeedback(ConversationMessage $message, bool $isRetry): string
    {
        if ($message->message_type === 'text') {
            return $isRetry
                ? 'Mensagem reenviada pelo WhatsApp com sucesso.'
                : 'Mensagem enviada pelo WhatsApp com sucesso.';
        }

        return $isRetry
            ? 'Anexo reenviado pelo WhatsApp com sucesso.'
            : 'Anexo enviado pelo WhatsApp com sucesso.';
    }
}
