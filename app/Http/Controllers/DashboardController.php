<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MetaEmbeddedSignupSetting;
use App\Models\SubscriptionInvoice;
use App\Models\WhatsappInstance;
use App\Services\CustomerUsageMetricsService;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class DashboardController extends Controller
{
    public function __invoke(Request $request, OnboardingManager $onboarding, CustomerUsageMetricsService $usageMetrics): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $organization = $request->user()->organization;
        $organizationId = $organization->id;
        $query = Conversation::query()->where('organization_id', $organizationId);
        $stats = (clone $query)->selectRaw("COUNT(*) AS total, COALESCE(SUM(unread_count), 0) AS unread, SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting, SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count, SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_count, SUM(CASE WHEN status != 'closed' AND assigned_user_id IS NULL THEN 1 ELSE 0 END) AS unassigned")->first();
        $today = now()->startOfDay();
        $dailyCounts = (clone $query)->where('created_at', '>=', $today->copy()->subDays(6))
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');
        $dailyVolume = collect(range(6, 0))->map(function (int $daysAgo) use ($today, $dailyCounts): array {
            $day = $today->copy()->subDays($daysAgo);

            return [
                'label' => $day->translatedFormat('D'),
                'date' => $day->format('d/m'),
                'count' => (int) ($dailyCounts[$day->toDateString()] ?? 0),
            ];
        });
        $maxDailyVolume = max(1, (int) $dailyVolume->max('count'));
        $channelCounts = WhatsappInstance::query()->where('organization_id', $organizationId)
            ->where('is_active', true)->where('status', 'connected')
            ->selectRaw('provider, COUNT(*) AS total')->groupBy('provider')->pluck('total', 'provider');
        $metaSetting = MetaEmbeddedSignupSetting::active();
        $sevenDayPeriod = $usageMetrics->period('7d');
        $currentMonthPeriod = $usageMetrics->period('current_month');

        return view('dashboard', [
            'stats' => $stats,
            'dailyVolume' => $dailyVolume,
            'maxDailyVolume' => $maxDailyVolume,
            'newToday' => (int) ($dailyCounts[$today->toDateString()] ?? 0),
            'messagesToday' => ConversationMessage::query()->where('organization_id', $organizationId)
                ->where('created_at', '>=', $today)
                ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) AS inbound, SUM(CASE WHEN direction = 'outbound' THEN 1 ELSE 0 END) AS outbound")
                ->first(),
            'closedToday' => (clone $query)->where('status', 'closed')->where('closed_at', '>=', $today)->count(),
            'activeChannels' => $channelCounts->sum(),
            'channelCounts' => $channelCounts,
            'metaAllowed' => $onboarding->providerAllowed($organization, 'whatsapp_meta'),
            'evolutionAllowed' => $onboarding->providerAllowed($organization, 'evolution'),
            'metaReady' => $metaSetting?->isReady() ?? false,
            'recentConversations' => (clone $query)->with('contact:id,name')->orderByDesc('last_message_at')->orderByDesc('id')->limit(6)->get(['id', 'contact_id', 'status', 'last_message_at', 'unread_count']),
            'sevenDayMessages' => $this->safely(fn () => $usageMetrics->messages((int) $organizationId, $sevenDayPeriod)),
            'monthlyAiUsage' => $this->safely(fn () => $usageMetrics->aiSummary((int) $organizationId, $currentMonthPeriod)),
            'storageUsage' => $this->safely(fn () => $usageMetrics->storage((int) $organizationId)),
            'openInvoiceCount' => SubscriptionInvoice::query()
                ->whereHas('subscription', fn ($query) => $query->where('organization_id', $organizationId))
                ->where('status', 'pending')
                ->count(),
        ]);
    }

    private function safely(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
