<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class KeywordRoutingService
{
    public function __construct(
        private readonly AutomationSettingsService $settingsService,
    ) {
    }

    public function routeForIncomingMessage(Conversation $conversation, ConversationMessage $message): bool
    {
        $conversation->loadMissing(['organization.departments', 'currentDepartment']);

        if ((bool) ($conversation->metadata['awaiting_department_selection'] ?? false)) {
            return false;
        }

        if (
            (bool) ($conversation->metadata['awaiting_internal_audience_choice'] ?? false)
            || (bool) ($conversation->metadata['awaiting_internal_registration'] ?? false)
            || (bool) ($conversation->metadata['awaiting_internal_department_selection'] ?? false)
        ) {
            return false;
        }

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        if (! $settings['keyword_routing_enabled']) {
            return false;
        }

        $targetDepartment = $this->matchDepartment(
            $conversation->organization->departments()
                ->where('is_active', true)
                ->where('is_public_entry', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            $settings['keyword_routing_rules'],
            (string) ($message->body ?? '')
        );

        if (! $targetDepartment || $targetDepartment->id === $conversation->current_department_id) {
            return false;
        }

        $fromDepartmentId = $conversation->current_department_id;

        $conversation->forceFill([
            'current_department_id' => $targetDepartment->id,
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $targetDepartment->id,
            'event_type' => 'conversation.auto_routed_department',
            'description' => 'Atendimento encaminhado automaticamente por regra de palavra-chave.',
            'from_department_id' => $fromDepartmentId,
            'to_department_id' => $targetDepartment->id,
            'metadata' => [
                'message_id' => $message->id,
                'matched_department_id' => $targetDepartment->id,
                'matched_department_name' => $targetDepartment->name,
                'message_body' => $message->body,
            ],
        ]);

        return true;
    }

    /**
     * @param Collection<int, Department> $departments
     */
    private function matchDepartment(Collection $departments, string $rulesText, string $body): ?Department
    {
        $normalizedBody = Str::lower(Str::ascii($body));

        if ($normalizedBody === '' || trim($rulesText) === '') {
            return null;
        }

        $departmentMap = $departments->mapWithKeys(fn (Department $department) => [
            Str::lower(Str::ascii($department->name)) => $department,
            Str::lower(Str::ascii($department->slug)) => $department,
        ]);

        foreach (preg_split('/\r\n|\r|\n/', $rulesText) as $line) {
            $line = trim((string) $line);

            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=>')) {
                continue;
            }

            [$keywordsPart, $departmentPart] = array_map('trim', explode('=>', $line, 2));

            if ($keywordsPart === '' || $departmentPart === '') {
                continue;
            }

            $departmentKey = Str::lower(Str::ascii($departmentPart));
            /** @var Department|null $department */
            $department = $departmentMap->get($departmentKey);

            if (! $department) {
                continue;
            }

            $keywords = array_filter(array_map(
                fn (string $keyword) => trim(Str::lower(Str::ascii($keyword))),
                preg_split('/,/', $keywordsPart) ?: []
            ));

            foreach ($keywords as $keyword) {
                if ($keyword !== '' && str_contains($normalizedBody, $keyword)) {
                    return $department;
                }
            }
        }

        return null;
    }
}
