<?php

namespace App\Http\Controllers;

use App\Models\UserBusinessHour;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user()->load('businessHours');

        return view('profile.edit', [
            'user' => $user,
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->existingBusinessHours($user),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['nullable', 'string', 'min:6', 'max:255', 'confirmed'],
            'tutorials_enabled' => ['nullable', 'boolean'],
            'business_hours' => ['nullable', 'array'],
            'business_hours.*.is_unavailable' => ['nullable', 'boolean'],
            'business_hours.*.intervals' => ['nullable', 'array'],
            'business_hours.*.intervals.*.starts_at' => ['nullable', 'date_format:H:i'],
            'business_hours.*.intervals.*.ends_at' => ['nullable', 'date_format:H:i'],
        ]);

        $validated['tutorials_enabled'] = filter_var(
            $request->input('tutorials_enabled', true),
            FILTER_VALIDATE_BOOL
        );

        if (blank($validated['password'] ?? null)) {
            unset($validated['password']);
        } else {
            $validated['password'] = Hash::make((string) $validated['password']);
        }

        $user->update($validated);
        $this->syncBusinessHours($user->id, $user->organization_id, $request);

        return redirect()
            ->route('profile.edit')
            ->with('success', 'Perfil atualizado com sucesso.');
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
    private function existingBusinessHours($user): array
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

    private function syncBusinessHours(int $userId, int $organizationId, Request $request): void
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
                ->where('user_id', $userId)
                ->where('day_of_week', $dayOfWeek)
                ->delete();

            if ($isUnavailable || $intervals->isEmpty()) {
                UserBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'user_id' => $userId,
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
                    'user_id' => $userId,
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
