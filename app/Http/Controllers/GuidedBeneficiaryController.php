<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ExternalReference;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GuidedBeneficiaryController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ErproSchedulingClient $erpro,
    ) {}

    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeReview($request, $conversation);
        $state = $this->reviewState($conversation);

        return response()->json(['data' => [
            'version' => (int) $state['version'],
            'requests' => $state['group']['requests'],
        ]]);
    }

    public function store(Request $request, Conversation $conversation, string $beneficiary): JsonResponse
    {
        $this->authorizeReview($request, $conversation);
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'identity_confirmed' => ['accepted'],
        ]);
        $state = $this->reviewState($conversation);
        abort_unless((int) $state['version'] === (int) $data['expected_version'], 409);
        $this->requestIndex($state, $beneficiary);

        try {
            $customer = $this->erpro->get($conversation->organization, $request->user(), 'customers/'.$data['customer_id'])['data'] ?? [];
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
        abort_unless((string) ($customer['id'] ?? '') === (string) $data['customer_id'] && filled($customer['name'] ?? null), 422);

        $result = DB::transaction(function () use ($request, $conversation, $beneficiary, $data) {
            $locked = Conversation::query()->where('organization_id', $conversation->organization_id)
                ->lockForUpdate()->findOrFail($conversation->id);
            $this->authorizeReview($request, $locked);
            $state = $this->reviewState($locked);
            abort_unless((int) $state['version'] === (int) $data['expected_version'], 409);
            $index = $this->requestIndex($state, $beneficiary);
            $entry = &$state['group']['requests'][$index];
            $links = ExternalReference::query()->where([
                'organization_id' => $locked->organization_id,
                'entity_type' => Contact::class,
                'entity_id' => $locked->contact_id,
                'system' => 'erpro',
                'resource_type' => 'customer',
            ])->get();
            $id = (string) $data['customer_id'];
            if ($entry['beneficiary']['type'] === 'self') {
                abort_unless($links->count() === 1 && (string) $links->first()->external_id === $id, 409, 'Valide primeiro o vínculo do solicitante.');
            } elseif ($entry['beneficiary']['type'] === 'third_party') {
                abort_if($links->contains(fn ($link) => (string) $link->external_id === $id), 409, 'O beneficiário precisa de cadastro distinto do solicitante.');
            }
            foreach ($state['group']['requests'] as $i => $other) {
                abort_if($i !== $index && (string) data_get($other, 'identity.customer_id') === $id, 409, 'Cadastro já associado a outra solicitação deste grupo.');
            }
            $entry['identity'] = [
                'status' => 'operator_verified',
                'customer_id' => $id,
                'verified_by_user_id' => (int) $request->user()->id,
                'verified_at' => now()->toISOString(),
            ];
            unset($state['group']['planning']);
            $state['version'] = (int) $state['version'] + 1;
            $metadata = $locked->metadata;
            $metadata['guided_scheduling'] = $state;
            $locked->update(['metadata' => $metadata]);

            return ['version' => $state['version'], 'request' => $entry];
        }, 3);

        return response()->json(['data' => $result]);
    }

    private function authorizeReview(Request $request, Conversation $conversation): void
    {
        abort_unless($request->user() && $this->access->enabled($request->user(), $conversation)
            && app(ConversationPermissionService::class)->canReply($request->user(), $conversation), 403);
        abort_unless((bool) $conversation->requires_human || $conversation->assigned_user_id !== null, 409);
        abort_unless(data_get($conversation->organization->settings, 'services_automation.group_beneficiary_names_enabled') === true, 403);
    }

    private function reviewState(Conversation $conversation): array
    {
        $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
        abort_unless(data_get($state, 'group.status') === 'awaiting_human' && isset($state['version']), 409);

        return $state;
    }

    private function requestIndex(array $state, string $beneficiary): int
    {
        foreach ($state['group']['requests'] as $index => $entry) {
            if ($entry['id'] === $beneficiary) {
                return $index;
            }
        }
        abort(404);
    }
}
