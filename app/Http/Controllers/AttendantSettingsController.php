<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserBusinessHour;
use App\Services\Mail\InstanceMailService;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AttendantSettingsController extends Controller
{
    public function __construct(
        private readonly InstanceMailService $instanceMailService,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.attendants.index', [
            'users' => User::query()
                ->with('departments')
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.attendants.form', [
            'user' => new User([
                'role' => User::ROLE_ATTENDANT,
                'is_active' => true,
                'show_attendant_name_on_messages' => null,
            ]),
            'departments' => $this->departments($organization->id),
            'memberships' => [],
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->defaultBusinessHours(),
            'isEdit' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $validated = $this->validateUser($request, $organization);
        abort_if($validated['role'] === User::ROLE_ADMIN && ! $request->user()->isAdmin(), 403);

        $user = User::query()->create($validated + [
            'organization_id' => $organization->id,
            'password' => Hash::make((string) $validated['password']),
        ]);

        $this->syncMemberships($user, $request, $organization->id);
        $this->syncBusinessHours($user, $request, $organization->id);

        $statusMessage = 'Atendente cadastrado com sucesso.';
        $token = Password::broker()->createToken($user);
        $setupUrl = route('password.reset.form', [
            'token' => $token,
            'email' => $user->email,
        ]);

        try {
            $sent = $this->instanceMailService->sendWelcomeForUser($user, $setupUrl);
            $statusMessage .= $sent
                ? ' Os dados de acesso foram enviados por e-mail.'
                : ' O cadastro foi concluido, mas o e-mail de acesso nao foi entregue porque o mailer padrao atual nao envia mensagens reais.';
        } catch (\Throwable $exception) {
            report($exception);
            $statusMessage .= ' O cadastro foi concluido, mas o e-mail de acesso nao pode ser enviado.';
        }

        return redirect()->route('settings.attendants.index')->with('success', $statusMessage);
    }

    public function edit(Request $request, User $user): View|RedirectResponse
    {
        abort_if($user->is_platform_admin, 403, 'Conta da plataforma protegida. Use o perfil pessoal.');
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($user->organization_id === $organization->id, 403);

        return view('settings.attendants.form', [
            'user' => $user->load(['departments', 'businessHours']),
            'departments' => $this->departments($organization->id),
            'memberships' => $user->departments->keyBy('id'),
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->existingBusinessHours($user),
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is_platform_admin, 403, 'Conta da plataforma protegida. Use o perfil pessoal.');
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($user->organization_id === $organization->id, 403);

        $validated = $this->validateUser($request, $organization, $user);
        if ($validated['role'] !== $user->role) {
            abort_unless($request->user()->isAdmin(), 403);
            abort_if($request->user()->id === $user->id, 403, 'Não altere seu próprio perfil.');
            abort_if(ExternalReference::query()->where([
                'organization_id' => $organization->id, 'entity_type' => User::class,
                'entity_id' => $user->id, 'system' => 'erpro', 'resource_type' => 'user',
            ])->exists(), 422, 'Altere o perfil desta conta na gestão de profissionais do FeliTalk Serviços.');
        }
        abort_if($user->isAdmin() && ! $request->user()->isAdmin(), 403);
        abort_if($request->user()->id === $user->id && ! $validated['is_active'], 403, 'Não desative sua própria conta.');

        if (blank($validated['password'] ?? null)) {
            unset($validated['password']);
        } else {
            $validated['password'] = Hash::make((string) $validated['password']);
        }

        $user->update($validated);
        $this->syncMemberships($user, $request, $organization->id);
        $this->syncBusinessHours($user, $request, $organization->id);

        return redirect()->route('settings.attendants.index')->with('success', 'Atendente atualizado com sucesso.');
    }

    public function resendWelcome(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is_platform_admin, 403, 'Conta da plataforma protegida.');
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($user->organization_id === $organization->id, 403);

        $token = Password::broker()->createToken($user);
        $setupUrl = route('password.reset.form', [
            'token' => $token,
            'email' => $user->email,
        ]);

        try {
            $sent = $this->instanceMailService->sendWelcomeForUser($user, $setupUrl);

            return redirect()
                ->route('settings.attendants.edit', $user)
                ->with('success', $sent
                    ? 'E-mail de boas-vindas e redefinicao de senha reenviado com sucesso.'
                    : 'O reenvio foi processado, mas o mailer atual nao entrega mensagens reais.');
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()
                ->route('settings.attendants.edit', $user)
                ->with('error', 'Nao foi possivel reenviar o e-mail de acesso agora.');
        }
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && $user->canManageAttendants(), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateUser(Request $request, Organization $organization, ?User $user = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user?->id),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:6', 'max:255'],
            'role' => ['required', Rule::in([
                User::ROLE_ADMIN,
                User::ROLE_MANAGER,
                User::ROLE_RESPONSIBLE,
                User::ROLE_ATTENDANT,
                User::ROLE_VIEWER,
            ])],
            'is_active' => ['nullable', 'boolean'],
            'show_attendant_name_on_messages' => ['nullable', Rule::in(['inherit', '1', '0'])],
            'business_hours' => ['nullable', 'array'],
            'business_hours.*.is_unavailable' => ['nullable', 'boolean'],
            'business_hours.*.intervals' => ['nullable', 'array'],
            'business_hours.*.intervals.*.starts_at' => ['nullable', 'date_format:H:i'],
            'business_hours.*.intervals.*.ends_at' => ['nullable', 'date_format:H:i'],
        ]);

        $validated['is_active'] = $request->boolean('is_active');
        $validated['show_attendant_name_on_messages'] = match ((string) $request->input('show_attendant_name_on_messages', 'inherit')) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $validated['phone'] = PhoneNumber::normalize($validated['phone'] ?? null);

        if (filled($request->input('phone')) && ! PhoneNumber::isValid((string) $request->input('phone'))) {
            throw ValidationException::withMessages([
                'phone' => 'Informe um WhatsApp valido. Ex.: 11999999999, 5511999999999 ou +5511999999999.',
            ]);
        }

        return $validated;
    }

    private function syncMemberships(User $user, Request $request, int $organizationId): void
    {
        $payload = [];
        $memberships = $request->input('memberships', []);
        if (! is_array($memberships)) {
            throw ValidationException::withMessages(['memberships' => 'Vínculos de departamento inválidos.']);
        }
        $allowed = Department::query()->where('organization_id', $organizationId)
            ->whereIn('id', array_keys($memberships))->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($memberships as $departmentId => $membership) {
            if (! is_array($membership) || ! in_array((int) $departmentId, $allowed, true)) {
                throw ValidationException::withMessages(['memberships' => 'Departamento inválido para esta organização.']);
            }
            if (! filter_var($membership['enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }

            $departmentRole = (string) ($membership['role'] ?? 'attendant');
            if (! in_array($departmentRole, ['manager', 'responsible', 'attendant', 'viewer'], true)) {
                throw ValidationException::withMessages(['memberships' => 'Perfil de departamento inválido.']);
            }

            $payload[(int) $departmentId] = [
                'organization_id' => $organizationId,
                'role' => $departmentRole,
                'job_title' => filled($membership['job_title'] ?? null) ? (string) $membership['job_title'] : null,
                'hierarchy_level' => max(1, (int) ($membership['hierarchy_level'] ?? 100)),
                'can_view_descendant_histories' => filter_var($membership['can_view_descendant_histories'] ?? false, FILTER_VALIDATE_BOOL),
                'can_manual_sell_event_tables' => $departmentRole !== 'viewer'
                    && filter_var($membership['can_manual_sell_event_tables'] ?? false, FILTER_VALIDATE_BOOL),
                'is_active' => true,
            ];
        }

        $user->departments()->sync($payload);
    }

    /**
     * @return Collection<int, Department>
     */
    private function departments(int $organizationId)
    {
        return Department::query()
            ->with('parentDepartment')
            ->where('organization_id', $organizationId)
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
     * @return array<int, array{is_unavailable:bool,intervals:array<int, array{starts_at:?string,ends_at:?string}>}>
     */
    private function defaultBusinessHours(): array
    {
        return collect($this->weekDays())->mapWithKeys(function ($label, $day) {
            $isWeekend = in_array($day, [0, 6], true);

            return [$day => [
                'is_unavailable' => $isWeekend,
                'intervals' => $isWeekend ? [] : [[
                    'starts_at' => '08:00',
                    'ends_at' => '18:00',
                ]],
            ]];
        })->all();
    }

    /**
     * @return array<int, array{is_unavailable:bool,intervals:array<int, array{starts_at:?string,ends_at:?string}>}>
     */
    private function existingBusinessHours(User $user): array
    {
        $defaults = $this->defaultBusinessHours();

        foreach ($user->businessHours->groupBy('day_of_week') as $day => $hoursByDay) {
            $isUnavailable = $hoursByDay->every(fn ($hours) => (bool) $hours->is_unavailable);
            $intervals = $hoursByDay
                ->reject(fn ($hours) => $hours->is_unavailable || ! $hours->starts_at || ! $hours->ends_at)
                ->sortBy('interval_order')
                ->map(fn ($hours) => [
                    'starts_at' => $hours->starts_at?->format('H:i'),
                    'ends_at' => $hours->ends_at?->format('H:i'),
                ])
                ->values()
                ->all();

            $defaults[(int) $day] = [
                'is_unavailable' => $isUnavailable && empty($intervals),
                'intervals' => $intervals,
            ];
        }

        return $defaults;
    }

    private function syncBusinessHours(User $user, Request $request, int $organizationId): void
    {
        $payload = $request->input('business_hours', []);

        foreach (array_keys($this->weekDays()) as $dayOfWeek) {
            $row = $payload[$dayOfWeek] ?? [];
            $isUnavailable = filter_var($row['is_unavailable'] ?? false, FILTER_VALIDATE_BOOL);
            $intervals = collect($row['intervals'] ?? [])
                ->map(fn ($interval) => [
                    'starts_at' => ($interval['starts_at'] ?? null) ?: null,
                    'ends_at' => ($interval['ends_at'] ?? null) ?: null,
                ])
                ->filter(fn ($interval) => $interval['starts_at'] && $interval['ends_at'])
                ->values();

            UserBusinessHour::query()
                ->where('user_id', $user->id)
                ->where('day_of_week', $dayOfWeek)
                ->delete();

            if ($isUnavailable || $intervals->isEmpty()) {
                UserBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'user_id' => $user->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => 1,
                    'starts_at' => null,
                    'ends_at' => null,
                    'is_unavailable' => true,
                ]);

                continue;
            }

            foreach ($intervals as $index => $interval) {
                UserBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'user_id' => $user->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => $index + 1,
                    'starts_at' => $interval['starts_at'],
                    'ends_at' => $interval['ends_at'],
                    'is_unavailable' => false,
                ]);
            }
        }
    }
}
