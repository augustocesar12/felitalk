<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Services\Templates\MessageTemplateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MessageTemplateController extends Controller
{
    public function index(Request $request): View
    {
        $organization = $this->authorizedOrganization($request);
        $manageableDepartmentIds = $this->manageableDepartmentIds($request, $organization);

        $templates = MessageTemplate::query()
            ->with('department')
            ->withCount('usages')
            ->where('organization_id', $organization->id)
            ->when(
                $manageableDepartmentIds !== null,
                fn ($query) => $query->whereIn('department_id', $manageableDepartmentIds)
            )
            ->orderBy('channel')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('settings.message-templates.index', [
            'templates' => $templates,
            'systemTemplates' => MessageTemplateService::systemTemplateCatalog(),
            'limitedDepartmentManagerAccess' => $manageableDepartmentIds !== null,
        ]);
    }

    public function create(Request $request): View
    {
        $organization = $this->authorizedOrganization($request);
        $manageableDepartmentIds = $this->manageableDepartmentIds($request, $organization);

        $systemKey = $manageableDepartmentIds === null
            ? $request->string('system_key')->toString()
            : '';
        $systemTemplate = MessageTemplateService::systemTemplateCatalog()[$systemKey] ?? null;

        return view('settings.message-templates.form', [
            'template' => new MessageTemplate([
                'channel' => $systemTemplate['channel'] ?? MessageTemplate::CHANNEL_WHATSAPP,
                'name' => $systemTemplate['name'] ?? '',
                'system_key' => $systemKey ?: null,
                'category' => $systemTemplate['category'] ?? '',
                'subject' => $systemTemplate['subject'] ?? '',
                'body' => $systemTemplate['body'] ?? '',
                'is_active' => true,
                'sort_order' => 100,
            ]),
            'isEdit' => false,
            'systemTemplates' => MessageTemplateService::systemTemplateCatalog(),
            'departmentOptions' => $this->departmentOptions($organization->id, $manageableDepartmentIds),
            'limitedDepartmentManagerAccess' => $manageableDepartmentIds !== null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->authorizedOrganization($request);

        $validated = $this->validateTemplate($request, $organization, manageableDepartmentIds: $this->manageableDepartmentIds($request, $organization));
        $validated['organization_id'] = $organization->id;
        $validated['created_by'] = $request->user()?->id;

        MessageTemplate::query()->create($validated);

        return redirect()
            ->route('settings.message-templates.index')
            ->with('success', 'Template cadastrado com sucesso.');
    }

    public function edit(Request $request, MessageTemplate $template): View
    {
        $this->authorizeTemplate($request, $template);
        $organization = $this->authorizedOrganization($request);
        $manageableDepartmentIds = $this->manageableDepartmentIds($request, $organization);

        return view('settings.message-templates.form', [
            'template' => $template,
            'isEdit' => true,
            'systemTemplates' => MessageTemplateService::systemTemplateCatalog(),
            'departmentOptions' => $this->departmentOptions($organization->id, $manageableDepartmentIds),
            'limitedDepartmentManagerAccess' => $manageableDepartmentIds !== null,
        ]);
    }

    public function update(Request $request, MessageTemplate $template): RedirectResponse
    {
        $organization = $this->authorizeTemplate($request, $template);

        $template->update($this->validateTemplate(
            $request,
            $organization,
            $template,
            $this->manageableDepartmentIds($request, $organization)
        ));

        return redirect()
            ->route('settings.message-templates.index')
            ->with('success', 'Template atualizado com sucesso.');
    }

    private function validateTemplate(
        Request $request,
        Organization $organization,
        ?MessageTemplate $template = null,
        ?array $manageableDepartmentIds = null
    ): array {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'system_key' => [
                'nullable',
                'string',
                'max:120',
                Rule::unique('message_templates', 'system_key')
                    ->where('organization_id', $organization->id)
                    ->where('channel', $request->string('channel')->toString())
                    ->ignore($template?->id),
            ],
            'channel' => ['required', Rule::in(array_keys(MessageTemplate::channelOptions()))],
            'department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where('organization_id', $organization->id),
            ],
            'category' => ['nullable', 'string', 'max:80'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]) + [
            'is_active' => false,
            'sort_order' => 100,
        ];

        if ($manageableDepartmentIds !== null) {
            abort_unless(
                in_array((int) ($validated['department_id'] ?? 0), $manageableDepartmentIds, true),
                403
            );

            $validated['channel'] = MessageTemplate::CHANNEL_WHATSAPP;
            $validated['system_key'] = null;
        }

        $validated['department_id'] = filled($validated['department_id'] ?? null)
            ? (int) $validated['department_id']
            : null;

        return $validated;
    }

    private function authorizedOrganization(Request $request): Organization
    {
        abort_unless($request->user()?->canManageMessageTemplates(), 403);

        return Organization::query()->findOrFail($request->user()->organization_id);
    }

    private function authorizeTemplate(Request $request, MessageTemplate $template): Organization
    {
        $organization = $this->authorizedOrganization($request);

        abort_unless($template->organization_id === $organization->id, 403);
        $manageableDepartmentIds = $this->manageableDepartmentIds($request, $organization);

        if ($manageableDepartmentIds !== null) {
            abort_unless(
                $template->department_id !== null
                && in_array((int) $template->department_id, $manageableDepartmentIds, true),
                403
            );
        }

        return $organization;
    }

    /**
     * @return array<int, int>|null
     */
    private function manageableDepartmentIds(Request $request, Organization $organization): ?array
    {
        $user = $request->user();

        if (! $user || ! $user->hasRestrictedDepartmentManagerScope()) {
            return null;
        }

        return $user->managedDepartmentIdsAsManager($organization->id);
    }

    private function departmentOptions(int $organizationId, ?array $manageableDepartmentIds)
    {
        return Department::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->when(
                $manageableDepartmentIds !== null,
                fn ($query) => $query->whereIn('id', $manageableDepartmentIds),
                fn ($query) => $query
            )
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }
}
