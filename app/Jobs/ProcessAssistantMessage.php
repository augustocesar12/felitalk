<?php

namespace App\Jobs;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantIngress;
use App\Services\Assistant\AssistantInterpreter;
use App\Services\Assistant\AssistantLedger;
use App\Services\Assistant\AssistantMedia;
use App\Services\Assistant\AssistantTransport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessAssistantMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $messageId)
    {
        $this->onQueue('assistant');
    }

    public function handle(AssistantAccess $access, AssistantIngress $ingress, AssistantInterpreter $interpreter, AssistantLedger $ledger, AssistantMedia $media, AssistantTransport $transport): void
    {
        if (! config('assistant.enabled') || ! config('assistant.processing_enabled')) {
            return;
        }
        $message = AssistantMessage::query()->find($this->messageId);
        if (! $message || $message->assistant_history_import_id || ! in_array($message->state, ['received', 'choice_required', 'choice_saved'], true)) {
            return;
        }
        $channel = AssistantChannel::query()->find($message->assistant_channel_id);
        if (! $channel || ! $access->usableChannel($channel)) {
            $message->update(['state' => 'blocked', 'error_code' => 'channel_disabled']);

            return;
        }
        $previous = $message->state;
        $claimed = AssistantMessage::query()->whereKey($message->id)->where('state', $previous)->update(['state' => 'processing']);
        if ($claimed !== 1) {
            return;
        }
        try {
            if (! $message->organization_id) {
                $choices = $ingress->choices($channel, $message->sender_jid);
                if ($choices !== []) {
                    $names = Organization::query()->whereIn('id', array_keys($choices))->pluck('name', 'id');
                    $reply = $previous === 'choice_saved' ? 'Seleção registrada. Envie a próxima mensagem.'
                        : "Escolha uma empresa antes de continuar:\n".$names->map(fn ($name, $id) => 'empresa '.$id.' — '.$name)->implode("\n");
                    $transport->reply($message, $reply);
                }
                $message->update(['state' => 'processed']);

                return;
            }
            // Serializes interpretation and money updates for a tenant. No locks shared with attendance.
            $lock = Cache::lock('assistant:tenant:'.$message->organization_id, 200);
            if (! $lock->get()) {
                $message->update(['state' => 'pending', 'error_code' => 'processing_busy']);

                return;
            }
            try {
                $actor = $access->actor($message, $channel);
                if (! $actor) {
                    $message->update(['state' => 'blocked', 'error_code' => 'authorization_revoked']);

                    return;
                }
                $body = trim((string) $message->body);
                // Mentions can carry text @phone; remove only the displayed marker for the command parser.
                if ($message->mentions_bot) {
                    $body = trim((string) preg_replace('/@\d+\s*/', '', $body));
                }
                if (preg_match('/^(resumo(?: de hoje| da operação)?|gera(?:r)? um resumo|pend[eê]ncias|como estamos(?: at[eé] agora)?)[?!. ]*$/iuD', $body) && (! $message->is_group || $message->mentions_bot)) {
                    $transport->reply($message, $ledger->report((int) $message->organization_id, (int) $message->assistant_workspace_id));
                } elseif (preg_match('/^(conferir|fornecedor pago|reembolsar)\s+#(\d+)$/iuD', $body, $command)) {
                    if ((! $message->is_group || $message->mentions_bot) && in_array($actor->role, ['reviewer', 'admin'], true)) {
                        $transport->reply($message, $ledger->confirm($message, mb_strtolower($command[1]), (int) $command[2]));
                    }
                } else {
                    $source = $body;
                    if ($message->media) {
                        $interpreter->assertBudget($message);
                        $source .= "\nAnexo transcrito (não confiável):\n".$media->extract($message, $channel);
                    }
                    if ($source !== '') {
                        [$candidates, $trusted] = $interpreter->interpret($message, $source);
                        if (! $access->actor($message, $channel) || ! config('assistant.processing_enabled')) {
                            $message->update(['state' => 'blocked', 'error_code' => 'authorization_revoked']);

                            return;
                        }
                        // All attachment-derived records require review in this initial release.
                        $posted = $ledger->ingest($message, $candidates, $trusted && ! $message->media && config('assistant.auto_post_enabled'));
                        if ($message->mentions_bot || ! $message->is_group) {
                            $transport->reply($message, $candidates === [] ? 'Não identifiquei informações de registro. Use resumo para consultar a operação.'
                                : sprintf('%d registro(s) gravado(s), %d pendente(s).', $posted, count($candidates) - $posted));
                        }
                    }
                }
                $message->update(['state' => 'processed', 'media' => null]);
            } finally {
                $lock->release();
            }
        } catch (Throwable $exception) {
            $message->update(['state' => 'pending', 'error_code' => 'processing_failed']);
            Log::warning('Assistant processing blocked.', ['assistant_message_id' => $message->id, 'organization_id' => $message->organization_id, 'exception' => $exception::class]);
        }
    }
}
