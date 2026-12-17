<?php

namespace App\Services\Assistant;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class AssistantTransport
{
    public function __construct(private AssistantAccess $access, private AssistantIngress $ingress) {}

    public function reply(AssistantMessage $message, string $text): void
    {
        if ($message->assistant_history_import_id || ! config('assistant.processing_enabled') || ($message->is_group && ! $message->mentions_bot)) {
            return;
        }
        $channel = AssistantChannel::query()->find($message->assistant_channel_id);
        if (! $channel || ! $this->access->usableChannel($channel)) {
            return;
        }
        if ($message->organization_id) {
            if (! $this->access->actor($message, $channel)) {
                return;
            }
        } elseif ($message->is_group || $this->ingress->choices($channel, $message->sender_jid) === []) {
            return;
        }
        if (! Cache::add('assistant:reply:'.$channel->id.':'.hash('sha256', $message->chat_jid), true, 5)) {
            return;
        }
        if (DB::table('assistant_outbox')->insertOrIgnore([
            'assistant_message_id' => $message->id, 'state' => 'claimed', 'created_at' => now(), 'updated_at' => now(),
        ]) !== 1) {
            return;
        }
        $outbox = DB::table('assistant_outbox')->where('assistant_message_id', $message->id);
        try {
            $response = Http::baseUrl(rtrim((string) config('services.evolution_go.base_url'), '/'))
                ->withHeaders(['apikey' => $channel->provider_token, 'instanceId' => $channel->remote_instance_id])
                ->acceptJson()->asJson()->connectTimeout(5)->timeout(15)->post('/send/text', [
                    'number' => $message->chat_jid, 'formatJid' => false, 'text' => mb_substr($text, 0, 3000),
                ]);
            $id = $response->json('data.Info.ID') ?? $response->json('data.id');
            $outbox->update(['state' => $response->successful() && is_string($id) ? 'sent' : 'delivery_uncertain',
                'provider_message_id' => is_string($id) ? mb_substr($id, 0, 150) : null, 'updated_at' => now()]);
        } catch (Throwable) {
            // A timeout may have delivered. Never automatically resend.
            $outbox->update(['state' => 'delivery_uncertain', 'updated_at' => now()]);
        }
    }
}
