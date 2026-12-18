<?php

namespace App\Jobs;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantInterpreter;
use App\Services\Assistant\AssistantLedger;
use App\Services\Assistant\AssistantMedia;
use App\Services\Assistant\AssistantPizzaOrders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AnalyzeAssistantHistory implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $messageId, public int $userId)
    {
        $this->onQueue('assistant');
    }

    public function handle(AssistantAccess $access, AssistantInterpreter $interpreter, AssistantLedger $ledger, AssistantMedia $media): void
    {
        $message = AssistantMessage::query()->whereNotNull('assistant_history_import_id')->find($this->messageId);
        if (! $message || AssistantMessage::query()->whereKey($message->id)->whereIn('state', ['history_queued', 'history_requeued'])
            ->update(['state' => 'history_processing']) !== 1) {
            return;
        }
        $reclassify = $message->state === 'history_requeued';
        $lock = Cache::lock('assistant:tenant:'.$message->organization_id, 200);
        $locked = false;
        try {
            $locked = $lock->get();
            $user = User::query()->find($this->userId);
            $channel = AssistantChannel::query()->find($message->assistant_channel_id);
            $configuration = $channel ? $access->configuration((int) $message->organization_id, $channel) : null;
            if (! $locked || ! config('assistant.processing_enabled') || ! $user?->is_active || ! $user->isAdmin()
                || (int) $user->organization_id !== (int) $message->organization_id || ! $configuration
                || (int) $configuration->assistant_workspace_id !== (int) $message->assistant_workspace_id
                || ! $access->group((int) $message->organization_id, $channel->id, $message->chat_jid)
                || ! $message->historical_sender || $message->error_code === 'history_media_missing') {
                throw new RuntimeException('history_analysis_blocked');
            }
            // Historical names are labels only. No command parser, privileges or transport.
            // Only the conservative order grammar can be trusted for automatic posting.
            $source = 'Autor no arquivo: '.$message->historical_sender."\nData: ".$message->historical_at."\n".$message->body;
            if (DB::table('assistant_attachments')->where('assistant_message_id', $message->id)->where('organization_id', $message->organization_id)->exists()) {
                $interpreter->assertBudget($message);
                $source .= "\nAnexo transcrito (não confiável):\n".$media->extractStored($message);
            }
            if ($reclassify) {
                $candidates = app(AssistantPizzaOrders::class)->extract($message);
                if ($candidates === null || DB::table('assistant_attachments')->where('assistant_message_id', $message->id)->exists()) {
                    $message->update(['state' => 'history_v2_analyzed', 'error_code' => null]);

                    return;
                }
                $trusted = true;
            } else {
                [$candidates, $trusted] = $interpreter->interpret($message, $source);
            }
            // Only deterministic orders or instruction lists are eligible for historical auto-posting.
            $trusted = $trusted && app(AssistantPizzaOrders::class)->extract($message) !== null;
            if (! config('assistant.processing_enabled') || ! $access->configuration((int) $message->organization_id, $channel)
                || ! $access->group((int) $message->organization_id, $channel->id, $message->chat_jid)) {
                throw new RuntimeException('history_analysis_revoked');
            }
            $ledger->ingest($message, $candidates, $trusted && config('assistant.auto_post_enabled'), $reclassify);
            $message->update(['state' => $reclassify ? 'history_v2_analyzed' : 'history_analyzed', 'error_code' => null]);
        } catch (Throwable) {
            $message->update(['state' => 'historical', 'error_code' => $message->error_code === 'history_media_missing' ? 'history_media_missing' : 'history_analysis_failed']);
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        AssistantMessage::query()->whereKey($this->messageId)->whereNotNull('assistant_history_import_id')
            ->whereIn('state', ['history_queued', 'history_requeued', 'history_processing'])->update(['state' => 'historical', 'error_code' => 'history_analysis_failed']);
    }
}

