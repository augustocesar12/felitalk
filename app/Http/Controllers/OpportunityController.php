<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Opportunities\OpportunityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OpportunityController extends Controller
{
    public function __construct(private readonly OpportunityService $opportunities) {}

    public function index(Request $request): View
    {
        return view('opportunities.index', [
            'pipelines' => Pipeline::query()->where('organization_id', $request->user()->organization_id)
                ->where('is_active', true)->with(['stages', 'opportunities.contact', 'opportunities.owner'])->orderBy('sort_order')->get(),
        ]);
    }

    public function storeFromConversation(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless((int) $conversation->organization_id === (int) $request->user()->organization_id, 403);
        abort_if($request->user()->isViewer(), 403);
        $data = $request->validate([
            'stage_id' => ['required', Rule::exists('pipeline_stages', 'id')->where('organization_id', $conversation->organization_id)],
            'title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000'],
            'estimated_value' => ['nullable', 'integer', 'min:0'], 'expected_close_date' => ['nullable', 'date'],
            'owner_id' => ['nullable', Rule::exists('users', 'id')->where('organization_id', $conversation->organization_id)],
        ]);
        $stage = PipelineStage::query()->where('organization_id', $conversation->organization_id)->findOrFail($data['stage_id']);
        $this->opportunities->createFromConversation($conversation, $stage, $data, $request->user());

        return back()->with('success', 'Oportunidade criada a partir da conversa.');
    }

    public function moveStage(Request $request, Opportunity $opportunity): RedirectResponse
    {
        abort_unless((int) $opportunity->organization_id === (int) $request->user()->organization_id, 403);
        abort_if($request->user()->isViewer(), 403);
        $data = $request->validate([
            'stage_id' => ['required', Rule::exists('pipeline_stages', 'id')->where('organization_id', $opportunity->organization_id)],
        ]);
        $stage = PipelineStage::query()->where('organization_id', $opportunity->organization_id)->findOrFail($data['stage_id']);
        $this->opportunities->moveToStage($opportunity, $stage, $request->user());

        return back()->with('success', 'Etapa da oportunidade atualizada.');
    }

    public function update(Request $request, Opportunity $opportunity): RedirectResponse
    {
        abort_unless((int) $opportunity->organization_id === (int) $request->user()->organization_id, 403);
        abort_if($request->user()->isViewer(), 403);
        $opportunity->update($request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'owner_id' => ['nullable', Rule::exists('users', 'id')->where('organization_id', $opportunity->organization_id)],
            'estimated_value' => ['nullable', 'integer', 'min:0'],
            'expected_close_date' => ['nullable', 'date'],
        ]));

        return back()->with('success', 'Oportunidade atualizada.');
    }

    public function destroy(Request $request, Opportunity $opportunity): RedirectResponse
    {
        abort_unless((int) $opportunity->organization_id === (int) $request->user()->organization_id, 403);
        abort_if($request->user()->isViewer(), 403);
        $opportunity->delete();

        return back()->with('success', 'Oportunidade removida.');
    }
}
