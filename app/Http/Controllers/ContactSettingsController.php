<?php

namespace App\Http\Controllers;

use App\Models\Classroom;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Student;
use App\Models\Tag;
use App\Services\WhatsApp\ContactCatalogService;
use App\Services\Privacy\ContactAnonymizationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ContactSettingsController extends Controller
{
    public function __construct(
        private readonly ContactCatalogService $contactCatalogService,
        private readonly ContactAnonymizationService $contactAnonymizationService,
    ) {
    }

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.contacts.index', [
            'contacts' => Contact::query()
                ->with(['students', 'classrooms', 'tags'])
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->orderBy('phone')
                ->get(),
            'contactTypeOptions' => $this->contactTypeOptions(),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.contacts.form', [
            'contact' => new Contact([
                'contact_type' => 'candidate',
                'is_active' => true,
            ]),
            'contactTypeOptions' => $this->contactTypeOptions(),
            'students' => $this->students($organization->id),
            'classrooms' => $this->classrooms($organization->id),
            'tags' => $this->tags($organization->id),
            'isEdit' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $validated = $this->validateContact($request, $organization);

        $contact = new Contact([
            'organization_id' => $organization->id,
        ]);

        $this->contactCatalogService->save($contact, $organization->id, $validated);

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', 'Contato cadastrado com sucesso.');
    }

    public function edit(Request $request, Contact $contact): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        return view('settings.contacts.form', [
            'contact' => $contact->load(['students', 'classrooms', 'tags']),
            'contactTypeOptions' => $this->contactTypeOptions(),
            'students' => $this->students($organization->id),
            'classrooms' => $this->classrooms($organization->id),
            'tags' => $this->tags($organization->id),
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, Contact $contact): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        $validated = $this->validateContact($request, $organization, $contact);
        $this->contactCatalogService->save($contact, $organization->id, $validated);

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', 'Contato atualizado com sucesso.');
    }

    public function toggleActive(Request $request, Contact $contact): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        $contact->forceFill([
            'is_active' => ! $contact->is_active,
        ])->save();

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', $contact->is_active
                ? 'Contato reativado com sucesso.'
                : 'Contato inativado com sucesso.');
    }

    public function destroy(Request $request, Contact $contact): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        if ($contact->conversations()->exists()) {
            return redirect()
                ->route('settings.contacts.index')
                ->with('error', 'Este contato possui histórico de conversas. Inative o cadastro em vez de excluir.');
        }

        $contact->delete();

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', 'Contato excluido com sucesso.');
    }

    public function anonymize(Request $request, Contact $contact): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        $this->contactAnonymizationService->anonymize(
            $contact,
            $request->user(),
            'Anonimizacao manual pela area administrativa'
        );

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', 'Contato anonimizado com sucesso.');
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && $user->canManageContacts(), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateContact(Request $request, Organization $organization, ?Contact $contact = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => [
                'required',
                'string',
                'max:50',
                Rule::unique('contacts', 'phone')
                    ->where('organization_id', $organization->id)
                    ->ignore($contact?->id),
            ],
            'email' => ['nullable', 'email', 'max:255'],
            'document' => ['nullable', 'string', 'max:50'],
            'photo_url' => ['nullable', 'url', 'max:1000'],
            'contact_type' => ['required', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
            'relationship' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => [Rule::exists('students', 'id')->where('organization_id', $organization->id)],
            'new_students' => ['nullable', 'string', 'max:2000'],
            'classroom_ids' => ['nullable', 'array'],
            'classroom_ids.*' => [Rule::exists('classrooms', 'id')->where('organization_id', $organization->id)],
            'new_classrooms' => ['nullable', 'string', 'max:2000'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => [Rule::exists('tags', 'id')->where('organization_id', $organization->id)],
            'new_tags' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function contactTypeOptions(): array
    {
        return [
            'unknown' => 'Não definido',
            'student' => 'Aluno',
            'parent' => 'Responsavel',
            'candidate' => 'Candidato',
            'prospect' => 'Lead / interessado',
            'supplier' => 'Fornecedor',
            'employee' => 'Colaborador',
            'community' => 'Comunidade',
        ];
    }

    private function students(int $organizationId)
    {
        return Student::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    private function classrooms(int $organizationId)
    {
        return Classroom::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    private function tags(int $organizationId)
    {
        return Tag::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }
}
