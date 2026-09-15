<?php

namespace App\Services\AI;

use App\Exceptions\AIFeatureUnavailable;
use App\Models\ApiUsageLog;
use App\Models\Organization;

final class AIFeaturePolicy
{
    public function assertAllowed(Organization $organization, string $feature): void
    {
        if (! $organization->hasFeature('ai')) {
            throw new AIFeatureUnavailable('feature_disabled', 'A inteligência assistiva não está habilitada para esta organização.');
        }
        $budget = ($organization->settings ?? [])['ai_budget'] ?? [];
        $daily = ApiUsageLog::query()->where('organization_id', $organization->id)->where('created_at', '>=', now()->startOfDay())->sum('estimated_cost_usd');
        $monthly = ApiUsageLog::query()->where('organization_id', $organization->id)->where('created_at', '>=', now()->startOfMonth())->sum('estimated_cost_usd');
        $featureDaily = ApiUsageLog::query()->where('organization_id', $organization->id)->where('feature', 'ai_'.$feature)->where('created_at', '>=', now()->startOfDay())->sum('estimated_cost_usd');
        if ((float) ($budget['daily_usd'] ?? 0) > 0 && $daily >= (float) $budget['daily_usd']) {
            throw new AIFeatureUnavailable('daily_budget_exceeded', 'O limite diário de IA foi atingido. O atendimento continua normalmente.');
        }
        if ((float) ($budget['monthly_usd'] ?? 0) > 0 && $monthly >= (float) $budget['monthly_usd']) {
            throw new AIFeatureUnavailable('monthly_budget_exceeded', 'O limite mensal de IA foi atingido. O atendimento continua normalmente.');
        }
        if ((float) data_get($budget, 'features.'.$feature.'.daily_usd', 0) > 0 && $featureDaily >= (float) data_get($budget, 'features.'.$feature.'.daily_usd')) {
            throw new AIFeatureUnavailable('feature_budget_exceeded', 'O limite desta função de IA foi atingido.');
        }
    }
}
