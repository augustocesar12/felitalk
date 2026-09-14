<?php

namespace App\Http\Controllers;

use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PipelineController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeManager($request);

        return view('opportunities.pipelines', [
            'pipelines' => Pipeline::query()->where('organization_id', $request->user()->organization_id)
                ->with('stages')->orderBy('sort_order')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManager($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000']]);
        Pipeline::query()->create($data + [
            'organization_id' => $request->user()->organization_id,
            'sort_order' => (int) Pipeline::query()->where('organization_id', $request->user()->organization_id)->max('sort_order') + 1,
        ]);

        return back()->with('success', 'Pipeline criado.');
    }

    public function update(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $this->authorizePipeline($request, $pipeline);
        $pipeline->update($request->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]));

        return back()->with('success', 'Pipeline atualizado.');
    }

    public function destroy(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $this->authorizePipeline($request, $pipeline);
        abort_if($pipeline->opportunities()->exists(), 422, 'Pipeline possui oportunidades e deve ser apenas inativado.');
        $pipeline->stages()->delete();
        $pipeline->delete();

        return back()->with('success', 'Pipeline removido.');
    }

    public function storeStage(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $this->authorizePipeline($request, $pipeline);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'key' => ['required', 'alpha_dash:ascii', 'max:80', Rule::unique('pipeline_stages')->where('pipeline_id', $pipeline->id)],
            'type' => ['required', Rule::in(['open', 'won', 'lost'])],
            'default_probability' => ['required', 'integer', 'between:0,100'],
        ]);
        PipelineStage::query()->create($data + [
            'organization_id' => $pipeline->organization_id,
            'pipeline_id' => $pipeline->id,
            'sort_order' => (int) $pipeline->stages()->max('sort_order') + 1,
        ]);

        return back()->with('success', 'Etapa criada.');
    }

    public function updateStage(Request $request, Pipeline $pipeline, PipelineStage $stage): RedirectResponse
    {
        $this->authorizePipeline($request, $pipeline);
        abort_unless((int) $stage->organization_id === (int) $pipeline->organization_id
            && (int) $stage->pipeline_id === (int) $pipeline->id, 403);
        $stage->update($request->validate([
            'name' => ['required', 'string', 'max:255'], 'type' => ['required', Rule::in(['open', 'won', 'lost'])],
            'default_probability' => ['required', 'integer', 'between:0,100'],
            'sort_order' => ['required', 'integer', 'min:0'], 'is_active' => ['nullable', 'boolean'],
        ]));

        return back()->with('success', 'Etapa atualizada.');
    }

    public function destroyStage(Request $request, Pipeline $pipeline, PipelineStage $stage): RedirectResponse
    {
        $this->authorizePipeline($request, $pipeline);
        abort_unless((int) $stage->organization_id === (int) $pipeline->organization_id
            && (int) $stage->pipeline_id === (int) $pipeline->id, 403);
        abort_if($stage->opportunities()->exists(), 422, 'Etapa possui oportunidades e deve ser apenas inativada.');
        $stage->delete();

        return back()->with('success', 'Etapa removida.');
    }

    private function authorizePipeline(Request $request, Pipeline $pipeline): void
    {
        $this->authorizeManager($request);
        abort_unless((int) $pipeline->organization_id === (int) $request->user()->organization_id, 403);
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($request->user()->hasGlobalManagementAccess(), 403);
    }
}
