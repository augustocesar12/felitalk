<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\ContactCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConversationContactController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly ContactCatalogService $contactCatalogService,
    ) {
    }

    public function update(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($this->permissionService->canEditContact($request->user(), $conversation), 403);

        $organizationId = $conversation->organization_id;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'document' => ['nullable', 'string', 'max:50'],
            'photo_url' => ['nullable', 'url', 'max:1000'],
            'contact_type' => ['required', 'string', 'max:50'],
            'relationship' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => [Rule::exists('students', 'id')->where('organization_id', $organizationId)],
            'new_students' => ['nullable', 'string', 'max:2000'],
            'classroom_ids' => ['nullable', 'array'],
            'classroom_ids.*' => [Rule::exists('classrooms', 'id')->where('organization_id', $organizationId)],
            'new_classrooms' => ['nullable', 'string', 'max:2000'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => [Rule::exists('tags', 'id')->where('organization_id', $organizationId)],
            'new_tags' => ['nullable', 'string', 'max:1000'],
        ]);

        $contact = $conversation->contact()->firstOrFail();

        $this->contactCatalogService->save($contact, $organizationId, $validated);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Contato atualizado com sucesso.');
    }
}
