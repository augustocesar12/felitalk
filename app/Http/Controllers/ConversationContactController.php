<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\WhatsApp\ContactCatalogService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConversationContactController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly ContactCatalogService $contactCatalogService,
    ) {}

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
        // A generic form omits legacy fields; omission must not delete old links.
        if (! $request->hasAny(['student_ids', 'classroom_ids', 'new_students', 'new_classrooms'])) {
            $validated['preserve_school_links'] = true;
        }

        $this->contactCatalogService->save($contact, $organizationId, $validated);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Contato atualizado com sucesso.');
    }

    public function createFromSharedMessage(Request $request, Conversation $conversation, ConversationMessage $message): RedirectResponse
    {
        abort_unless($this->permissionService->canEditContact($request->user(), $conversation), 403);
        abort_unless($message->conversation_id === $conversation->id, 404);

        $validated = $request->validate([
            'shared_contact_index' => ['required', 'integer', 'min:0'],
        ]);

        $sharedContacts = collect($message->payload['parsed_shared_contacts'] ?? [])
            ->filter(fn ($item) => is_array($item))
            ->values();

        $sharedContact = $sharedContacts->get((int) $validated['shared_contact_index']);

        abort_unless(is_array($sharedContact), 422, 'Contato compartilhado nao encontrado nesta mensagem.');

        $phone = preg_replace('/\D+/', '', (string) ($sharedContact['phone'] ?? '')) ?: null;
        abort_unless(filled($phone), 422, 'O contato compartilhado nao possui telefone valido para cadastro.');

        $contact = Contact::query()->firstOrNew([
            'organization_id' => $conversation->organization_id,
            'phone' => $phone,
        ]);

        $isNew = ! $contact->exists;

        $this->contactCatalogService->save($contact, $conversation->organization_id, [
            'name' => trim((string) ($sharedContact['name'] ?? 'Contato compartilhado')),
            'phone' => $phone,
            'email' => $contact->email,
            'document' => $contact->document,
            'photo_url' => $contact->metadata['photo_url'] ?? null,
            'contact_type' => $contact->contact_type ?: 'unknown',
            'is_active' => true,
            'relationship' => $contact->relationship,
            'notes' => $contact->notes,
            'student_ids' => [],
            'new_students' => '',
            'classroom_ids' => [],
            'new_classrooms' => '',
            'tag_ids' => [],
            'new_tags' => '',
        ]);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', $isNew
                ? 'Contato criado a partir do compartilhamento.'
                : 'Contato existente atualizado a partir do compartilhamento.'
            );
    }
}
