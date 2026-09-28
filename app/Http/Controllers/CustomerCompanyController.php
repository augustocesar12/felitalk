<?php

namespace App\Http\Controllers;

use App\Models\AuditTrail;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\CustomerCompany;
use App\Models\Department;
use App\Models\User;
use App\Services\Customers\ConversationCompanyResolver;
use App\Services\Customers\CustomerCompanyAccess;
use App\Services\Customers\CustomerCompanyAudit;
use App\Services\Customers\CustomerCompanyContactService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Support\Cnpj;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerCompanyController extends Controller
{
    public function __construct(
        private readonly CustomerCompanyAccess $access,
        private readonly CustomerCompanyAudit $audit,
        private readonly CustomerCompanyContactService $contactLinks,
        private readonly ConversationCompanyResolver $companyResolver,
        private readonly ConversationPermissionService $conversationAccess,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->user($request);
        $search = trim((string) $request->query('search'));
        $normalizedSearch = CustomerCompany::normalizeTaxId($search);
        $query = CustomerCompany::query()->with(['department', 'responsibleUser'])->withCount(['contacts', 'conversations']);
        $this->access->applyVisibility($query, $user);
        $query->when($search !== '', function (Builder $query) use ($normalizedSearch, $search): void {
            $query->where(function (Builder $nested) use ($normalizedSearch, $search): void {
                $nested->where('legal_name', 'like', "%{$search}%")
                    ->orWhere('trade_name', 'like', "%{$search}%")
                    ->orWhere('tax_id', 'like', "%{$search}%")
                    ->when($normalizedSearch, fn (Builder $documents) => $documents->orWhere('tax_id_normalized', 'like', "%{$normalizedSearch}%"))
                    ->orWhereHas('contacts', fn (Builder $contacts) => $contacts->where(
                        fn (Builder $matches) => $matches->where('contacts.name', 'like', "%{$search}%")
                            ->orWhere('contacts.phone', 'like', "%{$search}%")
                    ));
            });
        });
        $query->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')->toString()));
        $query->when($request->integer('department_id'), fn (Builder $query, int $id) => $query->where('department_id', $id));
        $query->when($request->integer('responsible_user_id'), fn (Builder $query, int $id) => $query->where('responsible_user_id', $id));

        return view('customer-companies.index', [
            'companies' => $query->orderBy('legal_name')->paginate(20)->withQueryString(),
            'search' => $search,
            'departments' => $this->departments($user),
            'users' => $this->users($user),
            'statusOptions' => CustomerCompany::statusOptions(),
            'canCreate' => $user->canCreateCustomerCompanies(),
        ]);
    }

    public function create(Request $request): View
    {
        $user = $this->user($request);
        abort_unless($user->canCreateCustomerCompanies(), 403);
        $draftOnly = ! $user->canManageCustomerCompanies();

        return $this->form(
            new CustomerCompany(['status' => $draftOnly ? CustomerCompany::STATUS_DRAFT : CustomerCompany::STATUS_ACTIVE]),
            $user,
            false,
            $this->linkConversation($request, $user),
            $draftOnly,
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($user->canCreateCustomerCompanies(), 403);
        $draftOnly = ! $user->canManageCustomerCompanies();
        $data = $this->validatedCompany($request, $user, draftOnly: $draftOnly);
        $linkConversation = $this->linkConversation($request, $user);
        $relation = $linkConversation ? $request->validate([
            'contact_role' => ['nullable', 'string', 'max:100'],
            'contact_position' => ['nullable', 'string', 'max:150'],
            'contact_is_primary' => ['nullable', 'boolean'],
        ]) : [];
        $company = DB::transaction(function () use ($data, $linkConversation, $relation, $user): CustomerCompany {
            $company = CustomerCompany::query()->create(['organization_id' => $user->organization_id] + $data);
            $this->audit->record($company, 'customer_company.created', $user, after: $company->only($company->getFillable()));
            if ($linkConversation?->contact) {
                $this->contactLinks->link($company, $linkConversation->contact, [
                    'role' => $relation['contact_role'] ?? null,
                    'position' => $relation['contact_position'] ?? null,
                    'is_primary' => (bool) ($relation['contact_is_primary'] ?? false),
                ], $user);
                $this->companyResolver->changeContext($linkConversation, $company, $user);
            }

            return $company;
        });

        if ($linkConversation) {
            return redirect()->route('conversations.show', $linkConversation)->with('success', 'Empresa criada, contato vinculado e contexto do atendimento definido.');
        }

        return redirect()->route('customer-companies.show', $company)->with('success', 'Empresa cliente criada com sucesso.');
    }

    public function show(Request $request, CustomerCompany $customerCompany): View
    {
        $user = $this->user($request);
        abort_unless($this->access->canView($user, $customerCompany), 403);
        $customerCompany->load(['department', 'responsibleUser', 'contacts' => fn ($query) => $query->orderByDesc('customer_company_contact.is_primary')->orderBy('name')]);
        $lastInteractionByContact = Conversation::query()
            ->where('organization_id', $user->organization_id)
            ->where('customer_company_id', $customerCompany->id)
            ->whereIn('contact_id', $customerCompany->contacts->pluck('id'))
            ->selectRaw('contact_id, MAX(last_message_at) as last_interaction_at')
            ->groupBy('contact_id')
            ->pluck('last_interaction_at', 'contact_id');
        $customerCompany->contacts->each(fn (Contact $contact) => $contact->setAttribute(
            'last_company_interaction_at',
            $lastInteractionByContact->get($contact->id)
        ));

        $conversations = Conversation::query()
            ->where('customer_company_id', $customerCompany->id)
            ->with(['contact', 'currentDepartment', 'assignedUser', 'whatsappInstance'])
            ->latest('last_message_at');
        $this->conversationAccess->applyVisibility($conversations, $user);
        $visibleConversations = $conversations->get();
        $attachments = ConversationAttachment::query()
            ->where('organization_id', $user->organization_id)
            ->whereIn('conversation_id', $visibleConversations->pluck('id'))
            ->with(['conversation.contact', 'message'])
            ->latest('id')
            ->get();

        return view('customer-companies.show', [
            'company' => $customerCompany,
            'conversations' => $visibleConversations,
            'attachments' => $attachments,
            'contacts' => $customerCompany->contacts,
            'availableContacts' => Contact::query()->where('organization_id', $user->organization_id)
                ->whereNotIn('id', $customerCompany->contacts->pluck('id'))->orderBy('name')->get(),
            'audits' => AuditTrail::query()->where('organization_id', $user->organization_id)
                ->where('entity_type', CustomerCompany::class)->where('entity_id', $customerCompany->id)
                ->with('actor')->latest('occurred_at')->limit(25)->get(),
            'lastInteraction' => $visibleConversations->max('last_message_at'),
            'canManage' => $this->access->canManage($user, $customerCompany),
            'canLinkContacts' => $this->access->canLinkContacts($user, $customerCompany),
        ]);
    }

    public function edit(Request $request, CustomerCompany $customerCompany): View
    {
        $user = $this->user($request);
        abort_unless($this->access->canManage($user, $customerCompany), 403);

        return $this->form($customerCompany, $user, true);
    }

    public function update(Request $request, CustomerCompany $customerCompany): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canManage($user, $customerCompany), 403);
        $before = $customerCompany->only($customerCompany->getFillable());
        $customerCompany->update($this->validatedCompany($request, $user, $customerCompany));
        $this->audit->record($customerCompany, 'customer_company.updated', $user, $before, $customerCompany->fresh()->only($customerCompany->getFillable()));

        return redirect()->route('customer-companies.show', $customerCompany)->with('success', 'Empresa cliente atualizada.');
    }

    public function toggleStatus(Request $request, CustomerCompany $customerCompany): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canManage($user, $customerCompany), 403);
        $before = $customerCompany->status;
        $customerCompany->update(['status' => $before === CustomerCompany::STATUS_ACTIVE ? CustomerCompany::STATUS_INACTIVE : CustomerCompany::STATUS_ACTIVE]);
        $this->audit->record($customerCompany, 'customer_company.status_changed', $user, ['status' => $before], ['status' => $customerCompany->status]);

        return back()->with('success', 'Status da empresa atualizado.');
    }

    public function linkContact(Request $request, CustomerCompany $customerCompany): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canLinkContacts($user, $customerCompany), 403);
        $data = $request->validate([
            'contact_id' => ['required', Rule::exists('contacts', 'id')->where('organization_id', $user->organization_id)],
            'role' => ['nullable', 'string', 'max:100'], 'position' => ['nullable', 'string', 'max:150'],
            'is_primary' => ['nullable', 'boolean'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $contact = Contact::query()->where('organization_id', $user->organization_id)->findOrFail($data['contact_id']);
        DB::transaction(function () use ($customerCompany, $contact, $data): void {
            if ((bool) ($data['is_primary'] ?? false)) {
                DB::table('customer_company_contact')->where('customer_company_id', $customerCompany->id)->update(['is_primary' => false]);
            }
            $customerCompany->contacts()->syncWithoutDetaching([$contact->id => [
                'organization_id' => $customerCompany->organization_id,
                'role' => $data['role'] ?? null, 'position' => $data['position'] ?? null,
                'is_primary' => (bool) ($data['is_primary'] ?? false), 'notes' => $data['notes'] ?? null,
            ]]);
        });
        $this->audit->record($customerCompany, 'customer_company.contact_linked', $user, after: ['contact_id' => $contact->id, 'is_primary' => (bool) ($data['is_primary'] ?? false)]);

        return back()->with('success', 'Contato vinculado à empresa.');
    }

    public function unlinkContact(Request $request, CustomerCompany $customerCompany, Contact $contact): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canLinkContacts($user, $customerCompany), 403);
        abort_unless((int) $contact->organization_id === (int) $customerCompany->organization_id, 403);
        abort_unless($customerCompany->contacts()->where('contacts.id', $contact->id)->exists(), 404);
        $customerCompany->contacts()->detach($contact->id);
        $this->audit->record($customerCompany, 'customer_company.contact_unlinked', $user, before: ['contact_id' => $contact->id]);

        return back()->with('success', 'Vínculo removido sem excluir o contato.');
    }

    public function updateContact(Request $request, CustomerCompany $customerCompany, Contact $contact): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canLinkContacts($user, $customerCompany), 403);
        abort_unless((int) $contact->organization_id === (int) $customerCompany->organization_id, 403);
        $relation = $customerCompany->contacts()->where('contacts.id', $contact->id)->firstOrFail()->pivot;
        $data = $request->validate([
            'role' => ['nullable', 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_primary' => ['nullable', 'boolean'],
        ]);
        $before = [
            'contact_id' => $contact->id,
            'role' => $relation->role,
            'position' => $relation->position,
            'notes' => $relation->notes,
            'is_primary' => (bool) $relation->is_primary,
        ];
        $after = [
            'contact_id' => $contact->id,
            'role' => $data['role'] ?? null,
            'position' => $data['position'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_primary' => (bool) ($data['is_primary'] ?? false),
        ];
        DB::transaction(function () use ($after, $contact, $customerCompany): void {
            if ($after['is_primary']) {
                DB::table('customer_company_contact')->where('customer_company_id', $customerCompany->id)->update(['is_primary' => false]);
            }
            $customerCompany->contacts()->updateExistingPivot($contact->id, collect($after)->except('contact_id')->all());
        });
        $this->audit->record($customerCompany, 'customer_company.contact_updated', $user, $before, $after);

        return back()->with('success', 'Dados do vínculo atualizados.');
    }

    public function setPrimaryContact(Request $request, CustomerCompany $customerCompany, Contact $contact): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($this->access->canLinkContacts($user, $customerCompany), 403);
        abort_unless((int) $contact->organization_id === (int) $customerCompany->organization_id, 403);
        abort_unless($customerCompany->contacts()->where('contacts.id', $contact->id)->exists(), 404);
        DB::transaction(function () use ($customerCompany, $contact): void {
            DB::table('customer_company_contact')->where('customer_company_id', $customerCompany->id)->update(['is_primary' => false]);
            DB::table('customer_company_contact')->where('customer_company_id', $customerCompany->id)->where('contact_id', $contact->id)->update(['is_primary' => true]);
        });
        $this->audit->record($customerCompany, 'customer_company.primary_contact_changed', $user, after: ['contact_id' => $contact->id]);

        return back()->with('success', 'Contato principal atualizado.');
    }

    private function form(CustomerCompany $company, User $user, bool $isEdit, ?Conversation $linkConversation = null, bool $draftOnly = false): View
    {
        return view('customer-companies.form', [
            'company' => $company, 'departments' => $this->departments($user), 'users' => $this->users($user),
            'statusOptions' => CustomerCompany::statusOptions(), 'taxIdTypeOptions' => CustomerCompany::taxIdTypeOptions(),
            'isEdit' => $isEdit, 'linkConversation' => $linkConversation, 'draftOnly' => $draftOnly,
        ]);
    }

    private function validatedCompany(Request $request, User $user, ?CustomerCompany $company = null, bool $draftOnly = false): array
    {
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'max:255'], 'trade_name' => ['nullable', 'string', 'max:255'],
            'tax_id_type' => ['nullable', Rule::in(array_keys(CustomerCompany::taxIdTypeOptions()))],
            'tax_id' => [Rule::requiredIf(fn () => mb_strtolower((string) $request->input('tax_id_type')) === 'cnpj'), 'nullable', 'string', 'max:80', function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                if (mb_strtolower((string) $request->input('tax_id_type')) === 'cnpj' && ! Cnpj::isValid((string) $value)) {
                    $fail('Informe um CNPJ válido, incluindo os dígitos verificadores.');
                }
            }],
            'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'], 'status' => ['required', Rule::in(array_keys(CustomerCompany::statusOptions()))],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('organization_id', $user->organization_id)],
            'responsible_user_id' => ['nullable', Rule::exists('users', 'id')->where('organization_id', $user->organization_id)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $data['tax_id_type'] = filled($data['tax_id_type'] ?? null) ? mb_strtolower(trim($data['tax_id_type'])) : null;
        $data['tax_id_normalized'] = CustomerCompany::normalizeTaxId($data['tax_id'] ?? null);
        if ($data['tax_id_normalized'] === null) {
            $data['tax_id_type'] = null;
        } elseif ($data['tax_id_type'] === null) {
            $data['tax_id_type'] = 'other';
        }
        if ($data['tax_id_normalized'] && CustomerCompany::query()->where('organization_id', $user->organization_id)
            ->where('tax_id_type', $data['tax_id_type'])->where('tax_id_normalized', $data['tax_id_normalized'])
            ->when($company, fn (Builder $query) => $query->whereKeyNot($company->id))->exists()) {
            throw ValidationException::withMessages(['tax_id' => 'Já existe uma empresa com este documento fiscal neste tenant.']);
        }
        if ($draftOnly) {
            $data['status'] = CustomerCompany::STATUS_DRAFT;
            $data['responsible_user_id'] = null;
            $visibleDepartmentIds = $this->access->visibleDepartmentIds($user);
            if (! isset($data['department_id']) || ! in_array((int) $data['department_id'], $visibleDepartmentIds, true)) {
                throw ValidationException::withMessages(['department_id' => 'Selecione um departamento do qual você participa.']);
            }
        } elseif (! $user->hasGlobalManagementAccess()) {
            $managedDepartmentIds = $user->managedDepartmentIds((int) $user->organization_id);
            if (! isset($data['department_id']) || ! in_array((int) $data['department_id'], $managedDepartmentIds, true)) {
                throw ValidationException::withMessages(['department_id' => 'Selecione um departamento pelo qual você é responsável.']);
            }
        }

        return $data;
    }

    private function linkConversation(Request $request, User $user): ?Conversation
    {
        if (! $request->filled('link_conversation_id')) {
            return null;
        }

        $conversation = Conversation::query()
            ->where('organization_id', $user->organization_id)
            ->with('contact')
            ->findOrFail($request->integer('link_conversation_id'));
        abort_unless($conversation->contact && $this->conversationAccess->canEditContact($user, $conversation), 403);

        return $conversation;
    }

    private function user(Request $request): User
    {
        return $request->user() ?? abort(403);
    }

    private function departments(User $user)
    {
        return Department::query()->where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->when(! $user->hasGlobalManagementAccess(), fn (Builder $query) => $query->whereIn('id', $this->access->visibleDepartmentIds($user)))
            ->orderBy('name')->get();
    }

    private function users(User $user)
    {
        $managedDepartmentIds = $user->managedDepartmentIdsAsManager((int) $user->organization_id);

        return User::query()->where('organization_id', $user->organization_id)->where('is_active', true)
            ->when(! $user->hasGlobalManagementAccess(), fn (Builder $query) => $query->where(function (Builder $nested) use ($user, $managedDepartmentIds): void {
                $nested->whereKey($user->id)
                    ->orWhereHas('departments', fn (Builder $departments) => $departments->whereIn('departments.id', $managedDepartmentIds));
            }))->orderBy('name')->get();
    }
}
