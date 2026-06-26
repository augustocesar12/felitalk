<?php

namespace App\Http\Controllers;

use App\Services\Tutorial\TutorialProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TutorialProgressController extends Controller
{
    public function __construct(
        private readonly TutorialProgressService $tutorialProgressService,
    ) {
    }

    public function update(Request $request, string $tutorialKey): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['start', 'step', 'complete', 'dismiss', 'reset'])],
            'step_index' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $progress = $this->tutorialProgressService->update(
            $request->user(),
            $tutorialKey,
            (string) $validated['action'],
            isset($validated['step_index']) ? (int) $validated['step_index'] : null
        );

        return response()->json([
            'success' => true,
            'progress' => [
                'status' => $progress->status,
                'current_step_index' => $progress->current_step_index,
                'started_at' => $progress->started_at?->toIso8601String(),
                'completed_at' => $progress->completed_at?->toIso8601String(),
                'dismissed_at' => $progress->dismissed_at?->toIso8601String(),
                'last_seen_at' => $progress->last_seen_at?->toIso8601String(),
            ],
        ]);
    }
}
