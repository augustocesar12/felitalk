<?php

namespace App\Services\Tutorial;

use App\Models\User;
use App\Models\UserTutorialProgress;
use Illuminate\Support\Carbon;

class TutorialProgressService
{
    public function __construct(
        private readonly TutorialCatalogService $catalogService,
    ) {}

    public function currentPayload(?User $user, ?string $routeName): ?array
    {
        if (
            ! config('tutorials.enabled', false)
            || ! $user
            || ! $routeName
            || $user->tutorials_enabled === false
            || ! ($user->organization?->tutorialsEnabled() ?? true)
        ) {
            return null;
        }

        $tutorials = $this->catalogService->tutorialsForRoute($user, $routeName);

        if ($tutorials === []) {
            return null;
        }

        $progressMap = $user->tutorialProgress()
            ->whereIn('tutorial_key', collect($tutorials)->pluck('key')->all())
            ->get()
            ->keyBy('tutorial_key');

        $fallbackPayload = null;

        foreach ($tutorials as $tutorial) {
            /** @var UserTutorialProgress|null $progress */
            $progress = $progressMap->get($tutorial['key']);
            $status = $progress?->status ?? UserTutorialProgress::STATUS_NOT_STARTED;

            $steps = $tutorial['steps'] ?? [];

            if (! is_array($steps) || $steps === []) {
                continue;
            }

            $currentStepIndex = max(0, min((int) ($progress?->current_step_index ?? 0), count($steps) - 1));

            $payload = [
                'tutorial' => [
                    'key' => $tutorial['key'],
                    'title' => $tutorial['title'],
                    'description' => $tutorial['description'] ?? null,
                    'auto_launch' => (bool) ($tutorial['auto_launch'] ?? false),
                    'steps' => array_values($steps),
                ],
                'progress' => [
                    'status' => $status,
                    'current_step_index' => $currentStepIndex,
                    'last_seen_at' => $progress?->last_seen_at?->toIso8601String(),
                ],
            ];

            if (! in_array($status, [UserTutorialProgress::STATUS_COMPLETED, UserTutorialProgress::STATUS_DISMISSED], true)) {
                return $payload;
            }

            $fallbackPayload ??= $payload;
        }

        return $fallbackPayload;
    }

    public function update(User $user, string $tutorialKey, string $action, ?int $stepIndex = null): UserTutorialProgress
    {
        abort_unless(config('tutorials.enabled', false), 404);

        $tutorial = $this->catalogService->find($tutorialKey);
        abort_unless($tutorial !== null, 404);

        $progress = UserTutorialProgress::query()->firstOrCreate(
            [
                'user_id' => $user->id,
                'tutorial_key' => $tutorialKey,
            ],
            [
                'organization_id' => $user->organization_id,
                'status' => UserTutorialProgress::STATUS_NOT_STARTED,
                'current_step_index' => 0,
            ]
        );

        $steps = $tutorial['steps'] ?? [];
        $maxIndex = max(0, count($steps) - 1);
        $normalizedIndex = $stepIndex === null ? $progress->current_step_index : max(0, min($stepIndex, $maxIndex));
        $now = Carbon::now();

        match ($action) {
            'start' => $progress->forceFill([
                'status' => UserTutorialProgress::STATUS_IN_PROGRESS,
                'started_at' => $progress->started_at ?? $now,
                'dismissed_at' => null,
                'completed_at' => null,
                'current_step_index' => $normalizedIndex,
                'last_seen_at' => $now,
            ]),
            'step' => $progress->forceFill([
                'status' => UserTutorialProgress::STATUS_IN_PROGRESS,
                'started_at' => $progress->started_at ?? $now,
                'current_step_index' => $normalizedIndex,
                'last_seen_at' => $now,
            ]),
            'complete' => $progress->forceFill([
                'status' => UserTutorialProgress::STATUS_COMPLETED,
                'current_step_index' => $maxIndex,
                'completed_at' => $now,
                'dismissed_at' => null,
                'last_seen_at' => $now,
            ]),
            'dismiss' => $progress->forceFill([
                'status' => UserTutorialProgress::STATUS_DISMISSED,
                'dismissed_at' => $now,
                'last_seen_at' => $now,
            ]),
            'reset' => $progress->forceFill([
                'status' => UserTutorialProgress::STATUS_NOT_STARTED,
                'current_step_index' => 0,
                'started_at' => null,
                'completed_at' => null,
                'dismissed_at' => null,
                'last_seen_at' => $now,
            ]),
            default => abort(422, 'Acao de tutorial invalida.'),
        };

        $progress->save();

        return $progress->refresh();
    }
}
