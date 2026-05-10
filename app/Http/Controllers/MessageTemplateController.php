<?php

namespace App\Http\Controllers;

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

        $templates = MessageTemplate::query()
            ->where('organization_id', $organization->id)
            ->orderBy('channel')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('settings.message-templates.index', [
            'templates' => $templates,
            'systemTemplates' => MessageTemplateService::systemTemplateCatalog(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorizedOrganization($request);

        $systemKey = $request->string('system_key')->toString();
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
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->authorizedOrganization($request);

        $validated = $this->validateTemplate($request, $organization);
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

        return view('settings.message-templates.form', [
            'template' => $template,
            'isEdit' => true,
            'systemTemplates' => MessageTemplateService::systemTemplateCatalog(),
        ]);
    }

    public function update(Request $request, MessageTemplate $template): RedirectResponse
    {
        $organization = $this->authorizeTemplate($request, $template);

        $template->update($this->validateTemplate($request, $organization, $template));

        return redirect()
            ->route('settings.message-templates.index')
            ->with('success', 'Template atualizado com sucesso.');
    }

    private function validateTemplate(Request $request, Organization $organization, ?MessageTemplate $template = null): array
    {
        return $request->validate([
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
            'category' => ['nullable', 'string', 'max:80'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]) + [
            'is_active' => false,
            'sort_order' => 100,
        ];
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

        return $organization;
    }
}
