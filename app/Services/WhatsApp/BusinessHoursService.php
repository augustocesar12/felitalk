<?php

namespace App\Services\WhatsApp;

use App\Models\Department;
use App\Models\User;
use Carbon\CarbonInterface;

class BusinessHoursService
{
    public function isDepartmentOpen(Department $department, ?CarbonInterface $dateTime = null): bool
    {
        $dateTime ??= now();
        $dayOfWeek = (int) $dateTime->dayOfWeek;

        $hours = $department->businessHours()
            ->where('day_of_week', $dayOfWeek)
            ->get();

        if ($hours->isEmpty()) {
            return false;
        }

        $currentTime = $dateTime->format('H:i:s');

        foreach ($hours as $interval) {
            if ($interval->is_closed || ! $interval->opens_at || ! $interval->closes_at) {
                continue;
            }

            $opensAt = $this->normalizeTimeValue($interval->opens_at);
            $closesAt = $this->normalizeTimeValue($interval->closes_at);

            if ($opensAt !== null
                && $closesAt !== null
                && $currentTime >= $opensAt
                && $currentTime <= $closesAt) {
                return true;
            }
        }

        return false;
    }

    public function departmentHoursLabel(Department $department): string
    {
        $weekdays = $department->businessHours()
            ->whereIn('day_of_week', [1, 2, 3, 4, 5])
            ->get()
            ->groupBy('day_of_week');

        $firstOpenDay = $weekdays
            ->map(fn ($items) => $this->intervalLabels($items, 'opens_at', 'closes_at', 'is_closed'))
            ->first(fn ($labels) => ! empty($labels));

        if (! $firstOpenDay) {
            return 'Sem horario cadastrado';
        }

        return 'Segunda a sexta, ' . implode(', ', $firstOpenDay);
    }

    public function isUserAvailable(User $user, ?CarbonInterface $dateTime = null): bool
    {
        $dateTime ??= now();
        $dayOfWeek = (int) $dateTime->dayOfWeek;

        if (! $user->businessHours()->exists()) {
            return true;
        }

        $hours = $user->businessHours()
            ->where('day_of_week', $dayOfWeek)
            ->get();

        if ($hours->isEmpty()) {
            return false;
        }

        $currentTime = $dateTime->format('H:i:s');

        foreach ($hours as $interval) {
            if ($interval->is_unavailable || ! $interval->starts_at || ! $interval->ends_at) {
                continue;
            }

            $startsAt = $this->normalizeTimeValue($interval->starts_at);
            $endsAt = $this->normalizeTimeValue($interval->ends_at);

            if ($startsAt !== null
                && $endsAt !== null
                && $currentTime >= $startsAt
                && $currentTime <= $endsAt) {
                return true;
            }
        }

        return false;
    }

    public function userHoursLabel(User $user): string
    {
        if (! $user->businessHours()->exists()) {
            return 'Sem horario cadastrado';
        }

        $weekdays = $user->businessHours()
            ->whereIn('day_of_week', [1, 2, 3, 4, 5])
            ->get()
            ->groupBy('day_of_week');

        $firstOpenDay = $weekdays
            ->map(fn ($items) => $this->intervalLabels($items, 'starts_at', 'ends_at', 'is_unavailable'))
            ->first(fn ($labels) => ! empty($labels));

        if (! $firstOpenDay) {
            return 'Sem horario cadastrado';
        }

        return 'Segunda a sexta, ' . implode(', ', $firstOpenDay);
    }

    private function intervalLabels(iterable $items, string $startKey, string $endKey, string $closedKey): array
    {
        $labels = [];

        foreach ($items as $item) {
            if ($item->{$closedKey} || ! $item->{$startKey} || ! $item->{$endKey}) {
                continue;
            }

            $start = $this->normalizeTimeValue($item->{$startKey});
            $end = $this->normalizeTimeValue($item->{$endKey});

            if ($start === null || $end === null) {
                continue;
            }

            $labels[] = substr($start, 0, 5) . ' as ' . substr($end, 0, 5);
        }

        return $labels;
    }

    private function normalizeTimeValue(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->format('H:i:s');
        }

        if (is_string($value) && $value !== '') {
            return strlen($value) === 5 ? $value . ':00' : $value;
        }

        return null;
    }
}
