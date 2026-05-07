<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Student;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StudentSettingsController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.students.index', [
            'students' => Student::query()
                ->withCount('contacts')
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $this->resolveAuthorizedOrganization($request);

        return view('settings.students.form', [
            'student' => new Student([
                'contact_type' => 'student',
                'relationship' => 'student',
                'is_active' => true,
            ]),
            'isEdit' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        Student::query()->create($this->validateStudent($request) + [
            'organization_id' => $organization->id,
        ]);

        return redirect()
            ->route('settings.students.index')
            ->with('success', 'Aluno cadastrado com sucesso.');
    }

    public function edit(Request $request, Student $student): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($student->organization_id === $organization->id, 403);

        return view('settings.students.form', [
            'student' => $student,
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, Student $student): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($student->organization_id === $organization->id, 403);

        $student->update($this->validateStudent($request));

        return redirect()
            ->route('settings.students.index')
            ->with('success', 'Aluno atualizado com sucesso.');
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && ($user->isAdmin() || $user->isManager()), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateStudent(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'registration_code' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'document' => ['nullable', 'string', 'max:50'],
            'contact_type' => ['required', 'string', 'max:50'],
            'relationship' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]) + [
            'is_active' => $request->boolean('is_active'),
        ];
    }
}
