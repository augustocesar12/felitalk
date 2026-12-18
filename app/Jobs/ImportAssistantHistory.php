<?php

namespace App\Jobs;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantHistoryParser;
use App\Services\Assistant\AssistantMedia;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class ImportAssistantHistory implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $importId)
    {
        $this->onQueue('assistant');
    }

    public function handle(AssistantAccess $access, AssistantHistoryParser $parser, AssistantMedia $media): void
    {
        $query = DB::table('assistant_history_imports')->where('id', $this->importId);
        if ((clone $query)->where('state', 'queued')->update(['state' => 'processing', 'updated_at' => now()]) !== 1) {
            return;
        }
        $batch = $query->first();
        $disk = Storage::disk('local');
        $zip = null;
        $lock = Cache::lock('assistant:history:'.$batch->organization_id, 200);
        $locked = false;
        $counts = ['imported' => 0, 'duplicates' => 0, 'overlap' => 0, 'media' => 0, 'media_missing' => 0, 'unlinked_files' => 0];
        $state = 'completed';
        $started = microtime(true);
        try {
            $locked = $lock->get();
            $channel = AssistantChannel::query()->find($batch->assistant_channel_id);
            $user = User::query()->find($batch->user_id);
            $config = $channel ? $access->configuration((int) $batch->organization_id, $channel, false) : null;
            if (! $locked || ! $user?->is_active || ! $user->isAdmin() || (int) $user->organization_id !== (int) $batch->organization_id
                || ! $config || (int) $config->assistant_workspace_id !== (int) $batch->assistant_workspace_id
                || ! $access->group((int) $batch->organization_id, (int) $channel->id, $batch->chat_jid)) {
                throw new RuntimeException('history_not_authorized_or_busy');
            }
            $path = $disk->path($batch->upload_path);
            $files = [];
            if (str_ends_with($batch->upload_path, '.zip')) {
                if (! class_exists(ZipArchive::class)) {
                    throw new RuntimeException('history_zip_extension');
                }
                $zip = new ZipArchive;
                if ($zip->open($path, ZipArchive::RDONLY) !== true || $zip->numFiles > 1500) {
                    throw new RuntimeException('history_zip_invalid');
                }
                $textIndex = null;
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    if (! $entry || ($total += $entry['size']) > 100 * 1024 * 1024) {
                        throw new RuntimeException('history_zip_limit');
                    }
                    if (str_ends_with($entry['name'], '/')) {
                        continue;
                    }
                    $name = basename(str_replace('\\', '/', $entry['name']));
                    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'txt') {
                        if ($textIndex !== null || $entry['size'] > 5 * 1024 * 1024) {
                            throw new RuntimeException('history_zip_txt');
                        }
                        $textIndex = $i;
                    } else {
                        if (isset($files[$name])) {
                            throw new RuntimeException('history_duplicate_filename');
                        }
                        $files[$name] = $entry;
                    }
                }
                $text = $textIndex === null ? false : $zip->getFromIndex($textIndex, 5 * 1024 * 1024 + 1);
            } else {
                $text = file_get_contents($path, false, null, 0, 5 * 1024 * 1024 + 1);
            }
            if (! is_string($text) || strlen($text) > 5 * 1024 * 1024) {
                throw new RuntimeException('history_txt_limit');
            }
            $timezone = Organization::query()->findOrFail($batch->organization_id)->timezone ?: config('app.timezone');
            $rows = $parser->parse($text, $timezone);
            // WhatsApp exports contain no provider message IDs. Never replay the period
            // already covered by live ingestion (including the boundary minute).
            $firstLive = AssistantMessage::query()->where('organization_id', $batch->organization_id)
                ->where('assistant_workspace_id', $batch->assistant_workspace_id)->where('chat_jid', $batch->chat_jid)
                ->whereNull('assistant_history_import_id')->oldest('created_at')->value('created_at');
            $cutoff = $firstLive ? CarbonImmutable::parse($firstLive)->startOfMinute() : now()->startOfMinute();
            $linked = [];
            foreach ($rows as $row) {
                if (microtime(true) - $started > 125) {
                    $state = 'partial';
                    break;
                }
                if ($row['at']->gte($cutoff)) {
                    $counts['overlap']++;

                    continue;
                }
                $key = hash('sha256', implode('|', ['history', $batch->organization_id, $batch->assistant_workspace_id, $batch->chat_jid, $row['key']]));
                $message = AssistantMessage::query()->firstOrCreate(['event_key' => $key], [
                    'organization_id' => $batch->organization_id, 'assistant_workspace_id' => $batch->assistant_workspace_id,
                    'assistant_channel_id' => $batch->assistant_channel_id, 'assistant_history_import_id' => $batch->id,
                    'provider_message_id' => 'history-'.$key, 'chat_jid' => $batch->chat_jid, 'sender_jid' => '',
                    'is_group' => true, 'mentions_bot' => false, 'body' => $row['body'], 'state' => 'historical',
                    'historical_at' => $row['at']->setTimezone(config('app.timezone')), 'historical_sender' => $row['sender'],
                    'historical_attachment_name' => $row['attachment'], 'error_code' => ($row['missing_media'] || $row['attachment'] !== null) ? 'history_media_missing' : null,
                ]);
                $counts[$message->wasRecentlyCreated ? 'imported' : 'duplicates']++;
                if ($row['attachment'] !== null) {
                    $linked[$row['attachment']] = true;
                    if (DB::table('assistant_attachments')->where('assistant_message_id', $message->id)->exists()) {
                        if ($message->error_code === 'history_media_missing') {
                            $message->update(['error_code' => null]);
                        }

                        continue;
                    }
                    try {
                        $entry = $files[$row['attachment']] ?? null;
                        if (! $entry || $entry['size'] > config('assistant.max_media_bytes')) {
                            throw new RuntimeException('history_media_missing');
                        }
                        $binary = $zip->getFromIndex($entry['index'], (int) config('assistant.max_media_bytes') + 1);
                        if (! is_string($binary)) {
                            throw new RuntimeException('history_media_read');
                        }
                        $media->storeEvidence($message, $binary);
                        $message->update(['error_code' => null]);
                        $counts['media']++;
                    } catch (Throwable) {
                        $message->update(['error_code' => 'history_media_missing']);
                        $counts['media_missing']++;
                    }
                } elseif ($row['missing_media']) {
                    $counts['media_missing']++;
                }
            }
            $counts['unlinked_files'] = count(array_diff_key($files, $linked));
            if ($counts['media_missing'] || $counts['unlinked_files']) {
                $state = 'partial';
            }
        } catch (Throwable) {
            $state = 'failed';
        } finally {
            if ($zip instanceof ZipArchive) {
                try {
                    $zip->close();
                } catch (Throwable) {
                }
            }
            $disk->delete($batch->upload_path);
            if ($locked) {
                $lock->release();
            }
            $query->update(['state' => $state, 'result' => json_encode($counts, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $batch = DB::table('assistant_history_imports')->where('id', $this->importId)->first();
        if ($batch) {
            Storage::disk('local')->delete($batch->upload_path);
            DB::table('assistant_history_imports')->where('id', $this->importId)->update(['state' => 'failed', 'updated_at' => now()]);
        }
    }
}
