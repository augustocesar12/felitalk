<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\StaffMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StaffMemberSettingsController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.staff-members.index', [
            'staffMembers' => StaffMember::query()
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $this->resolveAuthorizedOrganization($request);

        return view('settings.staff-members.form', [
            'staffMember' => new StaffMember([
                'staff_type' => 'employee',
                'is_active' => true,
            ]),
            'isEdit' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        StaffMember::query()->create($this->validateStaffMember($request, $organization) + [
            'organization_id' => $organization->id,
        ]);

        return redirect()
            ->route('settings.staff-members.index')
            ->with('success', 'Pessoa interna cadastrada com sucesso.');
    }

    public function edit(Request $request, StaffMember $staffMember): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($staffMember->organization_id === $organization->id, 403);

        return view('settings.staff-members.form', [
            'staffMember' => $staffMember,
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, StaffMember $staffMember): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($staffMember->organization_id === $organization->id, 403);

        $staffMember->update($this->validateStaffMember($request, $organization, $staffMember));

        return redirect()
            ->route('settings.staff-members.index')
            ->with('success', 'Pessoa interna atualizada com sucesso.');
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && ($user->isAdmin() || $user->isManager()), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateStaffMember(Request $request, Organization $organization, ?StaffMember $staffMember = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'staff_type' => ['required', Rule::in(array_keys(StaffMember::typeOptions()))],
            'registration_code' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('staff_members', 'registration_code')
                    ->where('organization_id', $organization->id)
                    ->ignore($staffMember?->id),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'document' => ['nullable', 'string', 'max:50'],
            'department_name' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]) + [
            'is_active' => $request->boolean('is_active'),
        ];
    }
}
