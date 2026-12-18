<?php

namespace App\Services\Assistant;

use App\Jobs\ProcessAssistantMessage;
use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class AssistantIngress
{
    public function __construct(private AssistantAccess $access, private AssistantLimits $limits) {}

    public function choices(AssistantChannel $channel, string $sender): array
    {
        $choices = [];
        $links = DB::table('assistant_user_links')->where([
            'assistant_channel_id' => $channel->id, 'sender_jid' => $sender, 'is_active' => true,
        ])->get();
        foreach ($links as $link) {
            if ($config = $this->access->configuration((int) $link->organization_id, $channel)) {
                $choices[(int) $link->organization_id] = [$config, $link];
            }
        }

        return $choices;
    }

    public function accept(AssistantChannel $channel, AssistantEnvelope $event): void
    {
        if (! config('assistant.processing_enabled') || ! $this->access->usableChannel($channel)) {
            return;
        }
        $existing = AssistantMessage::query()->where('event_key', $event->key($channel->id))->first();
        if ($existing) {
            if (in_array($existing->state, ['received', 'choice_required', 'choice_saved'], true)) {
                ProcessAssistantMessage::dispatch($existing->id)->afterCommit();
            }

            return;
        }
        $config = null;
        $link = null;
        $choice = null;
        $state = 'received';
        if ($event->group) {
            $group = DB::table('assistant_groups')->where([
                'assistant_channel_id' => $channel->id, 'chat_jid' => $event->chat, 'is_active' => true,
            ])->first();
            if (! $group) {
                AssistantIngressDiagnostics::rejected((int) $channel->id, 'group_not_authorized');

                return;
            }
            $config = $this->access->configuration((int) $group->organization_id, $channel);
            $link = $this->access->link((int) $group->organization_id, $channel->id, $event->sender);
            if (! $config || ! $link) {
                AssistantIngressDiagnostics::rejected((int) $channel->id, ! $config ? 'configuration_unavailable' : 'sender_not_authorized');

                return;
            }
        } else {
            $choices = $this->choices($channel, $event->sender);
            if ($choices === []) {
                AssistantIngressDiagnostics::rejected((int) $channel->id, 'sender_not_authorized');

                return;
            }
            if (preg_match('/^empresa\s+(\d+)$/iD', trim($event->body), $match) && isset($choices[(int) $match[1]])) {
                $choice = (int) $match[1];
                $state = 'choice_saved';
            } elseif (count($choices) === 1) {
                [$config, $link] = reset($choices);
            } else {
                $selected = DB::table('assistant_sessions')->where([
                    'assistant_channel_id' => $channel->id, 'sender_jid' => $event->sender,
                ])->where('expires_at', '>', now())->value('organization_id');
                if ($selected && isset($choices[(int) $selected]) && ! preg_match('/^empresa\b/i', trim($event->body))) {
                    [$config, $link] = $choices[(int) $selected];
                } else {
                    $state = 'choice_required';
                }
            }
        }

        try {
            $message = DB::transaction(function () use ($channel, $event, $state, $config, $link, $choice) {
                if ($config) {
                    $locked = DB::table('assistant_configurations')->where('id', $config->id)->lockForUpdate()->first();
                    if (! $locked?->enabled || (int) $locked->assistant_channel_id !== (int) $channel->id
                        || (int) $locked->assistant_workspace_id !== (int) $config->assistant_workspace_id) {
                        AssistantIngressDiagnostics::rejected((int) $channel->id, 'configuration_changed');

                        return null;
                    }
                    $count = AssistantMessage::query()->where('organization_id', $config->organization_id)
                        ->whereNull('assistant_history_import_id')->where('created_at', '>=', now()->startOfDay())->count();
                    if ($count >= $this->limits->limit((int) $config->organization_id, 'assistant_daily_messages', 'max_daily_messages')) {
                        AssistantIngressDiagnostics::rejected((int) $channel->id, 'daily_limit');

                        return null;
                    }
                }
                $message = AssistantMessage::query()->create([
                    'organization_id' => $config?->organization_id,
                    'assistant_workspace_id' => $config?->assistant_workspace_id,
                    'assistant_channel_id' => $channel->id, 'event_key' => $event->key($channel->id),
                    'provider_message_id' => $event->id, 'chat_jid' => $event->chat, 'sender_jid' => $event->sender,
                    'actor_role' => $link?->role, 'is_group' => $event->group, 'mentions_bot' => $event->mentioned,
                    'body' => $config ? $event->body : null, 'media' => $config ? $event->media : null,
                    'state' => $state,
                ]);
                if ($choice !== null) {
                    DB::table('assistant_sessions')->updateOrInsert(
                        ['assistant_channel_id' => $channel->id, 'sender_jid' => $event->sender],
                        ['organization_id' => $choice, 'expires_at' => now()->addMinutes((int) config('assistant.selection_minutes')),
                            'created_at' => now(), 'updated_at' => now()]
                    );
                }

                return $message;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $message = AssistantMessage::query()->where('event_key', $event->key($channel->id))->first();
            if (! $message) {
                throw $exception;
            }
        }
        if ($message && in_array($message->state, ['received', 'choice_required', 'choice_saved'], true)) {
            ProcessAssistantMessage::dispatch($message->id)->afterCommit();
        }
    }
}
