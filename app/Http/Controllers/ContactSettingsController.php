<?php

namespace App\Http\Controllers;

use App\Legacy\School\SchoolContactCompatibility;
use App\Models\Contact;
use App\Models\CustomerCompany;
use App\Models\Organization;
use App\Models\Tag;
use App\Services\Customers\CustomerCompanyAccess;
use App\Services\Customers\CustomerCompanyContactService;
use App\Services\Features\FeatureManager;
use App\Services\Privacy\ContactAnonymizationService;
use App\Services\WhatsApp\ContactCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ContactSettingsController extends Controller
{
    public function __construct(
        private readonly ContactCatalogService $contactCatalogService,
        private readonly ContactAnonymizationService $contactAnonymizationService,
        private readonly SchoolContactCompatibility $schoolCompatibility,
        private readonly FeatureManager $features,
        private readonly CustomerCompanyAccess $companyAccess,
        private readonly CustomerCompanyContactService $companyContacts,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $schoolEnabled = $this->features->enabled($organization, 'school');
        $contacts = Contact::query()
            ->with([
                'tags',
                'customerCompanies' => fn ($query) => $this->companyAccess->applyVisibility($query, $request->user()),
            ])
            ->where('organization_id', $organization->id)
            ->orderBy('name')
            ->orderBy('phone')
            ->get();

        return view('settings.contacts.index', [
            'contacts' => $schoolEnabled ? $this->schoolCompatibility->hydrateMany($contacts) : $contacts,
            'contactTypeOptions' => $this->contactTypeOptions($schoolEnabled),
            'schoolEnabled' => $schoolEnabled,
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $schoolEnabled = $this->features->enabled($organization, 'school');
        $legacyOptions = $schoolEnabled
            ? $this->schoolCompatibility->options($organization->id)
            : ['students' => collect(), 'classrooms' => collect()];
        $companies = $this->companyOptions($request);
        $preselectedCompanyIds = collect([(int) $request->integer('customer_company_id')])
            ->filter(fn (int $id) => $companies->contains('id', $id))
            ->all();
        $contact = new Contact(['contact_type' => 'candidate', 'is_active' => true]);

        return view('settings.contacts.form', [
            'contact' => $schoolEnabled ? $this->schoolCompatibility->hydrate($contact) : $contact,
            'contactTypeOptions' => $this->contactTypeOptions($schoolEnabled),
            'students' => $legacyOptions['students'],
            'classrooms' => $legacyOptions['classrooms'],
            'tags' => $this->tags($organization->id),
            'companies' => $companies,
            'preselectedCompanyIds' => $preselectedCompanyIds,
            'schoolEnabled' => $schoolEnabled,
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
        $this->companyContacts->syncForContact(
            $contact,
            $this->companyOptions($request),
            $validated['customer_company_ids'] ?? [],
            $request->user(),
        );

        return redirect()
            ->route('settings.contacts.index')
            ->with('success', 'Contato cadastrado com sucesso.');
    }

    public function edit(Request $request, Contact $contact): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);
        $schoolEnabled = $this->features->enabled($organization, 'school');
        $legacyOptions = $schoolEnabled
            ? $this->schoolCompatibility->options($organization->id)
            : ['students' => collect(), 'classrooms' => collect()];
        $contact->load(['tags', 'customerCompanies']);

        return view('settings.contacts.form', [
            'contact' => $schoolEnabled ? $this->schoolCompatibility->hydrate($contact) : $contact,
            'contactTypeOptions' => $this->contactTypeOptions($schoolEnabled),
            'students' => $legacyOptions['students'],
            'classrooms' => $legacyOptions['classrooms'],
            'tags' => $this->tags($organization->id),
            'companies' => $this->companyOptions($request),
            'preselectedCompanyIds' => [],
            'schoolEnabled' => $schoolEnabled,
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, Contact $contact): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($contact->organization_id === $organization->id, 403);

        $validated = $this->validateContact($request, $organization, $contact);
        $this->contactCatalogService->save($contact, $organization->id, $validated);
        $this->companyContacts->syncForContact(
            $contact,
            $this->companyOptions($request),
            $validated['customer_company_ids'] ?? [],
            $request->user(),
        );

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
        $schoolEnabled = $this->features->enabled($organization, 'school');
        $companyIds = $this->companyOptions($request)->pluck('id')->all();
        $rules = [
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
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => [Rule::exists('tags', 'id')->where('organization_id', $organization->id)],
            'new_tags' => ['nullable', 'string', 'max:1000'],
            'customer_company_ids' => ['nullable', 'array'],
            'customer_company_ids.*' => ['integer', Rule::in($companyIds)],
        ];

        if ($schoolEnabled) {
            $rules += [
                'student_ids' => ['nullable', 'array'],
                'student_ids.*' => [Rule::exists('students', 'id')->where('organization_id', $organization->id)],
                'new_students' => ['nullable', 'string', 'max:2000'],
                'classroom_ids' => ['nullable', 'array'],
                'classroom_ids.*' => [Rule::exists('classrooms', 'id')->where('organization_id', $organization->id)],
                'new_classrooms' => ['nullable', 'string', 'max:2000'],
            ];
        }

        $validated = $request->validate($rules);
        $validated['preserve_school_links'] = ! $schoolEnabled;

        return $validated;
    }

    /**
     * @return array<string, string>
     */
    private function contactTypeOptions(bool $schoolEnabled): array
    {
        $options = [
            'unknown' => 'Não definido',
            'candidate' => 'Candidato',
            'prospect' => 'Lead / interessado',
            'supplier' => 'Fornecedor',
            'employee' => 'Colaborador',
            'community' => 'Comunidade',
        ];

        return $schoolEnabled
            ? ['student' => 'Aluno', 'parent' => 'Responsável'] + $options
            : $options;
    }

    private function tags(int $organizationId)
    {
        return Tag::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    private function companyOptions(Request $request)
    {
        $user = $request->user();
        $companies = $this->companyAccess->applyVisibility(
            CustomerCompany::query()->orderBy('trade_name')->orderBy('legal_name'),
            $user,
        )->get();

        return $companies
            ->filter(fn (CustomerCompany $company) => $this->companyAccess->canLinkContacts($user, $company))
            ->values();
    }
}
