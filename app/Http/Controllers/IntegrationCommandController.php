<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Opportunities\OpportunityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IntegrationCommandController extends Controller
{
    public function __construct(private readonly OpportunityService $opportunities) {}

    public function capabilities(Request $request)
    {
        $client = $request->attributes->get('integration_application');
        $features = array_unique(array_merge(config('product.plans.essential.features'), config('product.plans.pro.features'), array_keys(config('product.addons'))));

        return response()->json(['organization_id' => $client->organization_id, 'schema_version' => 1,
            'permissions' => $client->permissions,
            'features' => array_values(array_filter($features, fn ($f) => $client->organization->hasFeature($f)))]);
    }

    public function messages(Request $request, int $conversation)
    {
        $client = $request->attributes->get('integration_application');
        abort_unless(in_array('read', $client->permissions ?? [], true), 403);
        $model = Conversation::where('organization_id', $client->organization_id)->findOrFail($conversation);

        return response()->json($model->messages()->orderBy('id')->where('id', '>', max(0, $request->integer('after_id')))
            ->limit(100)->get(['id', 'body', 'direction', 'message_type', 'status', 'created_at']));
    }

    public function conversation(Request $request, int $conversation)
    {
        $client = $request->attributes->get('integration_application');
        abort_unless(in_array('read', $client->permissions ?? [], true), 403);
        $model = Conversation::where('organization_id', $client->organization_id)->findOrFail($conversation);

        return response()->json($model->only(['id', 'organization_id', 'contact_id', 'whatsapp_instance_id', 'status', 'assigned_user_id', 'current_department_id', 'last_message_at']));
    }

    public function store(Request $request)
    {
        $client = $request->attributes->get('integration_application');
        $data = $request->validate([
            'type' => 'required|in:message.send,opportunity.create', 'conversation_id' => 'required|integer',
            'body' => 'required_if:type,message.send|string|max:4000',
            'title' => 'required_if:type,opportunity.create|string|max:255',
            'value' => 'sometimes|integer|min:0',
            'priority' => 'prohibited', 'source' => 'prohibited', 'purpose' => 'prohibited',
            'human_precedence_exempt' => 'prohibited', 'deduplication_exempt' => 'prohibited',
            'cooldown_key' => 'prohibited',
        ]);
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $key), 422, 'Informe Idempotency-Key.');
        $permission = $data['type'] === 'message.send' ? 'messages:send' : 'crm:write';
        $feature = $data['type'] === 'message.send' ? 'conversations' : 'opportunities';
        abort_unless(in_array($permission, $client->permissions ?? [], true), 403);
        abort_unless($client->organization->hasFeature($feature), 403, 'Modulo indisponivel.');
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $result = DB::transaction(function () use ($client, $data, $key, $hash) {
            // Serialize commands per application; prevents concurrent duplicate side effects.
            $client->newQuery()->whereKey($client->id)->lockForUpdate()->first();
            $existing = DB::table('integration_commands')->where('integration_application_id', $client->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'Chave reutilizada com outro comando.');

                return json_decode($existing->result, true);
            }
            $conversation = Conversation::where('organization_id', $client->organization_id)->lockForUpdate()->findOrFail($data['conversation_id']);
            if ($data['type'] === 'message.send') {
                abort_unless($conversation->whatsappInstance?->is_active, 422, 'Conversa sem instancia ativa.');
                $intents = app(OutboundIntentService::class);
                $message = $intents->createSystemText(
                    $conversation,
                    $data['body'],
                    OutboundMessageSource::Integration,
                    OutboundMessagePurpose::Conversation,
                    ['source' => 'integration', 'integration_application_id' => $client->id],
                    idempotencyKey: 'integration-command:'.$client->id.':'.$key,
                );
                $event = $intents->request($message);
                $result = ['message_id' => $message->id, 'event_id' => $event->event_id, 'status' => 'pending'];
            } else {
                $pipeline = Pipeline::query()->where('organization_id', $client->organization_id)
                    ->where('is_active', true)
                    ->whereHas('stages', fn ($query) => $query
                        ->where('organization_id', $client->organization_id)
                        ->where('is_active', true))
                    ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')->first();
                abort_unless($pipeline, 422, 'Configure um pipeline ativo com ao menos uma etapa ativa.');
                $stage = PipelineStage::query()->where('organization_id', $client->organization_id)
                    ->where('pipeline_id', $pipeline->id)->where('is_active', true)
                    ->orderBy('sort_order')->orderBy('id')->firstOrFail();
                $created = $this->opportunities->createFromIntegration($conversation, $stage, [
                    'title' => $data['title'],
                    'estimated_value' => $data['value'] ?? 0,
                ], $client->name, $client->id);
                $opportunity = $created['opportunity'];
                $event = $created['event'];
                $result = ['opportunity_id' => $opportunity->id, 'event_id' => $event->event_id, 'status' => 'created'];
            }
            DB::table('integration_commands')->insert(['integration_application_id' => $client->id, 'idempotency_key' => $key,
                'request_hash' => $hash, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now()]);

            return $result;
        });

        return response()->json($result, 202);
    }
}
