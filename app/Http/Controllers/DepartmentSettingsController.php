<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DepartmentSettingsController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $user = $request->user();
        $limitedDepartmentManagerAccess = (bool) ($user?->hasRestrictedDepartmentManagerScope());
        $manageableDepartmentIds = $limitedDepartmentManagerAccess
            ? $user->managedDepartmentIdsAsManager($organization->id)
            : [];

        return view('settings.departments.index', [
            'departments' => Department::query()
                ->with('parentDepartment')
                ->where('organization_id', $organization->id)
                ->when(
                    $manageableDepartmentIds !== [],
                    fn ($query) => $query->whereIn('id', $manageableDepartmentIds)
                )
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'limitedDepartmentManagerAccess' => $limitedDepartmentManagerAccess,
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($request->user()?->hasGlobalManagementAccess(), 403);

        return view('settings.departments.form', [
            'department' => new Department([
                'is_active' => true,
                'is_public_entry' => true,
                'is_internal_entry' => false,
                'is_ticket_department' => false,
                'show_attendant_name_on_messages' => true,
            ]),
            'parents' => $this->parentOptions($organization->id),
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->defaultBusinessHours(),
            'isEdit' => false,
            'limitedDepartmentManagerAccess' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($request->user()?->hasGlobalManagementAccess(), 403);
        $validated = $this->validateDepartment($request, $organization);

        $department = Department::query()->create($validated + [
            'organization_id' => $organization->id,
        ]);

        $this->syncBusinessHours($department, $request, $organization->id);

        return redirect()->route('settings.departments.index')->with('success', 'Departamento cadastrado com sucesso.');
    }

    public function edit(Request $request, Department $department): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $limitedDepartmentManagerAccess = $this->isLimitedDepartmentManager($request, $department, $organization->id);
        abort_unless(
            $department->organization_id === $organization->id
            && ($request->user()?->hasGlobalManagementAccess() || $limitedDepartmentManagerAccess),
            403
        );

        return view('settings.departments.form', [
            'department' => $department->load('businessHours'),
            'parents' => $this->parentOptions($organization->id, $department->id),
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->existingBusinessHours($department),
            'isEdit' => true,
            'limitedDepartmentManagerAccess' => $limitedDepartmentManagerAccess,
        ]);
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $limitedDepartmentManagerAccess = $this->isLimitedDepartmentManager($request, $department, $organization->id);
        abort_unless(
            $department->organization_id === $organization->id
            && ($request->user()?->hasGlobalManagementAccess() || $limitedDepartmentManagerAccess),
            403
        );

        $validated = $this->validateDepartment($request, $organization, $department);

        if ($limitedDepartmentManagerAccess) {
            $department->update([
                'custom_message_variables' => $validated['custom_message_variables'] ?? null,
            ]);
        } else {
            $department->update($validated);
            $this->syncBusinessHours($department, $request, $organization->id);
        }

        return redirect()->route('settings.departments.index')->with('success', 'Departamento atualizado com sucesso.');
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && $user->canManageDepartmentVariables(), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateDepartment(Request $request, Organization $organization, ?Department $department = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('departments', 'slug')
                    ->where('organization_id', $organization->id)
                    ->ignore($department?->id),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'notification_email' => ['nullable', 'email', 'max:255'],
            'hierarchy_name' => ['nullable', 'string', 'max:255'],
            'parent_department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where('organization_id', $organization->id),
            ],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
            'is_public_entry' => ['nullable', 'boolean'],
            'is_internal_entry' => ['nullable', 'boolean'],
            'is_ticket_department' => ['nullable', 'boolean'],
            'show_attendant_name_on_messages' => ['nullable', 'boolean'],
            'custom_message_variables' => ['nullable', 'string', 'max:6000'],
            'sla_department_first_response_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'sla_notify_responsible_after_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'sla_notify_attendant_after_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'business_hours' => ['nullable', 'array'],
            'business_hours.*.is_closed' => ['nullable', 'boolean'],
            'business_hours.*.intervals' => ['nullable', 'array'],
            'business_hours.*.intervals.*.opens_at' => ['nullable', 'date_format:H:i'],
            'business_hours.*.intervals.*.closes_at' => ['nullable', 'date_format:H:i'],
        ]);

        $validated['slug'] = filled($validated['slug'] ?? null)
            ? Str::slug((string) $validated['slug'])
            : Str::slug((string) $validated['name']);
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');
        $validated['is_public_entry'] = $request->boolean('is_public_entry', true);
        $validated['is_internal_entry'] = $request->boolean('is_internal_entry');
        $validated['is_ticket_department'] = $request->boolean('is_ticket_department');
        $validated['show_attendant_name_on_messages'] = $request->boolean('show_attendant_name_on_messages', true);
        $validated['custom_message_variables'] = filled($validated['custom_message_variables'] ?? null)
            ? trim((string) $validated['custom_message_variables'])
            : null;
        $validated['sla_department_first_response_minutes'] = filled($validated['sla_department_first_response_minutes'] ?? null)
            ? (int) $validated['sla_department_first_response_minutes']
            : null;
        $validated['sla_attendant_first_response_minutes'] = $validated['sla_department_first_response_minutes'];
        $validated['sla_notify_responsible_after_minutes'] = filled($validated['sla_notify_responsible_after_minutes'] ?? null)
            ? (int) $validated['sla_notify_responsible_after_minutes']
            : null;
        $validated['sla_notify_attendant_after_minutes'] = filled($validated['sla_notify_attendant_after_minutes'] ?? null)
            ? (int) $validated['sla_notify_attendant_after_minutes']
            : null;

        return $validated;
    }

    private function isLimitedDepartmentManager(Request $request, Department $department, int $organizationId): bool
    {
        $user = $request->user();

        if (! $user || ! $user->hasRestrictedDepartmentManagerScope()) {
            return false;
        }

        return in_array($department->id, $user->managedDepartmentIdsAsManager($organizationId), true);
    }

    /**
     * @return \Illuminate\Support\Collection<int, Department>
     */
    private function parentOptions(int $organizationId, ?int $excludingDepartmentId = null)
    {
        return Department::query()
            ->where('organization_id', $organizationId)
            ->when($excludingDepartmentId, fn ($query) => $query->where('id', '!=', $excludingDepartmentId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    private function weekDays(): array
    {
        return [
            1 => 'Segunda-feira',
            2 => 'Terca-feira',
            3 => 'Quarta-feira',
            4 => 'Quinta-feira',
            5 => 'Sexta-feira',
            6 => 'Sabado',
            0 => 'Domingo',
        ];
    }

    /**
     * @return array<int, array{is_closed:bool,intervals:array<int, array{opens_at:?string,closes_at:?string}>}>
     */
    private function defaultBusinessHours(): array
    {
        return collect($this->weekDays())->mapWithKeys(function ($label, $day) {
            $isWeekend = in_array($day, [0, 6], true);

            return [$day => [
                'is_closed' => $isWeekend,
                'intervals' => $isWeekend ? [] : [[
                    'opens_at' => '08:00',
                    'closes_at' => '18:00',
                ]],
            ]];
        })->all();
    }

    /**
     * @return array<int, array{is_closed:bool,intervals:array<int, array{opens_at:?string,closes_at:?string}>}>
     */
    private function existingBusinessHours(Department $department): array
    {
        $defaults = $this->defaultBusinessHours();

        foreach ($department->businessHours->groupBy('day_of_week') as $day => $hoursByDay) {
            $isClosed = $hoursByDay->every(fn ($hours) => (bool) $hours->is_closed);
            $intervals = $hoursByDay
                ->reject(fn ($hours) => $hours->is_closed || ! $hours->opens_at || ! $hours->closes_at)
                ->sortBy('interval_order')
                ->map(fn ($hours) => [
                    'opens_at' => $hours->opens_at?->format('H:i'),
                    'closes_at' => $hours->closes_at?->format('H:i'),
                ])
                ->values()
                ->all();

            $defaults[(int) $day] = [
                'is_closed' => $isClosed && empty($intervals),
                'intervals' => $intervals,
            ];
        }

        return $defaults;
    }

    private function syncBusinessHours(Department $department, Request $request, int $organizationId): void
    {
        $payload = $request->input('business_hours', []);

        foreach (array_keys($this->weekDays()) as $dayOfWeek) {
            $row = $payload[$dayOfWeek] ?? [];
            $isClosed = filter_var($row['is_closed'] ?? false, FILTER_VALIDATE_BOOL);
            $intervals = collect($row['intervals'] ?? [])
                ->map(fn ($interval) => [
                    'opens_at' => ($interval['opens_at'] ?? null) ?: null,
                    'closes_at' => ($interval['closes_at'] ?? null) ?: null,
                ])
                ->filter(fn ($interval) => $interval['opens_at'] && $interval['closes_at'])
                ->values();

            DepartmentBusinessHour::query()
                ->where('department_id', $department->id)
                ->where('day_of_week', $dayOfWeek)
                ->delete();

            if ($isClosed || $intervals->isEmpty()) {
                DepartmentBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'department_id' => $department->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => 1,
                    'opens_at' => null,
                    'closes_at' => null,
                    'is_closed' => true,
                ]);

                continue;
            }

            foreach ($intervals as $index => $interval) {
                DepartmentBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'department_id' => $department->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => $index + 1,
                    'opens_at' => $interval['opens_at'],
                    'closes_at' => $interval['closes_at'],
                    'is_closed' => false,
                ]);
            }
        }
    }
}
