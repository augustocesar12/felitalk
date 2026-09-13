<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CrmOpportunity;
use App\Models\User;
use App\Support\BrazilianMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CrmOpportunityController extends Controller
{
    public function index(Request $request): View
    {
        $organizationId = (int) $request->user()->organization_id;
        $search = trim((string) $request->query('search'));
        $ownerId = $request->integer('owner_id') ?: null;

        $query = CrmOpportunity::query()
            ->with(['contact', 'conversation', 'assignedUser'])
            ->where('organization_id', $organizationId)
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($scope) use ($search) {
                    $scope->where('title', 'like', "%{$search}%")
                        ->orWhereHas('contact', fn ($contacts) => $contacts
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%"));
                });
            })
            ->when($ownerId, fn ($query) => $query->where('assigned_user_id', $ownerId));

        $opportunities = $query
            ->orderByRaw('next_action_at is null, next_action_at asc')
            ->latest('id')
            ->get();

        $pipelineValue = $opportunities->where('stage', '!=', 'won')->sum('value');
        $wonCount = $opportunities->where('stage', 'won')->count();
        $totalCount = $opportunities->count();

        return view('crm.index', [
            'stageOptions' => CrmOpportunity::stageOptions(),
            'opportunitiesByStage' => $opportunities->groupBy('stage'),
            'pipelineValue' => $pipelineValue,
            'totalCount' => $totalCount,
            'conversionRate' => $totalCount > 0 ? (int) round(($wonCount / $totalCount) * 100) : 0,
            'dueTodayCount' => $opportunities->filter(fn (CrmOpportunity $opportunity) => $opportunity->next_action_at?->isToday())->count(),
            'contacts' => Contact::query()->where('organization_id', $organizationId)->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'phone']),
            'users' => User::query()->where('organization_id', $organizationId)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'conversations' => Conversation::query()->where('organization_id', $organizationId)->latest('last_message_at')->limit(100)->get(['id', 'contact_id']),
            'search' => $search,
            'ownerId' => $ownerId,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if($request->user()->isViewer(), 403);

        $organizationId = (int) $request->user()->organization_id;
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('organization_id', $organizationId)],
            'conversation_id' => ['nullable', Rule::exists('conversations', 'id')->where('organization_id', $organizationId)],
            'assigned_user_id' => ['nullable', Rule::exists('users', 'id')->where('organization_id', $organizationId)],
            'stage' => ['required', Rule::in(array_keys(CrmOpportunity::stageOptions()))],
            'value' => ['nullable', 'string', 'max:30'],
            'probability' => ['nullable', 'integer', 'between:0,100'],
            'source' => ['nullable', 'string', 'max:60'],
            'next_action_at' => ['nullable', 'date'],
            'next_action' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $validated['organization_id'] = $organizationId;
        $validated['assigned_user_id'] ??= $request->user()->id;
        $validated['value'] = BrazilianMoney::parseToCents($validated['value'] ?? null);
        $validated['probability'] ??= 10;

        CrmOpportunity::query()->create($validated);

        return redirect()->route('crm.index')->with('success', 'Oportunidade criada no funil.');
    }

    public function updateStage(Request $request, CrmOpportunity $opportunity): RedirectResponse
    {
        abort_unless((int) $opportunity->organization_id === (int) $request->user()->organization_id, 403);
        abort_if($request->user()->isViewer(), 403);

        $validated = $request->validate([
            'stage' => ['required', Rule::in(array_keys(CrmOpportunity::stageOptions()))],
        ]);

        $opportunity->update([
            'stage' => $validated['stage'],
            'probability' => $this->stageProbability($validated['stage']),
            'won_at' => $validated['stage'] === 'won' ? now() : null,
        ]);

        return back()->with('success', 'Etapa da oportunidade atualizada.');
    }

    private function stageProbability(string $stage): int
    {
        return match ($stage) {
            'new' => 10,
            'qualification' => 25,
            'visit_scheduled' => 50,
            'proposal' => 75,
            'won' => 100,
            default => 10,
        };
    }
}
