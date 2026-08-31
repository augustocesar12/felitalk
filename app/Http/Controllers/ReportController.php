<?php

namespace App\Http\Controllers;

use App\Models\ApiUsageLog;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\DepartmentPaymentProduct;
use App\Models\Organization;
use App\Models\User;
use App\Services\WhatsApp\BusinessHoursService;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Services\WhatsApp\ConversationSlaService;
use App\Support\BrazilianMoney;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly ConversationPermissionService $permissionService,
        private readonly ConversationSlaService $slaService,
        private readonly BusinessHoursService $businessHoursService,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scope = $this->resolveDepartmentScope($request->user(), $organization->id);

        $departmentIds = $this->resolveSelectedDepartmentIds($request, $scope['allowed_department_ids']);
        $attendantIds = $this->parseIdCollection($request->input('attendant_ids', []));
        $paymentCreatedByIds = $this->parseIdCollection($request->input('payment_created_by_ids', []));
        $productIds = $this->parseIdCollection($request->input('product_ids', []));
        $paymentStatuses = collect($request->input('payment_statuses', []))
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();
        $paymentProviders = collect($request->input('payment_providers', []))
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        $status = $request->string('status', 'all')->toString();
        $conversationType = $request->string('conversation_type', 'all')->toString();
        $paymentDateField = $request->string('payment_date_field', 'created_at')->toString();
        $paymentSearch = trim($request->string('payment_search')->toString());
        $dateFrom = $request->string('date_from')->toString();
        $dateTo = $request->string('date_to')->toString();
        $amountMinInput = $request->string('payment_amount_min')->toString();
        $amountMaxInput = $request->string('payment_amount_max')->toString();

        $from = $dateFrom !== '' ? Carbon::parse($dateFrom)->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $dateTo !== '' ? Carbon::parse($dateTo)->endOfDay() : now()->endOfDay();
        $amountMin = $amountMinInput !== '' ? BrazilianMoney::parseToCents($amountMinInput) : null;
        $amountMax = $amountMaxInput !== '' ? BrazilianMoney::parseToCents($amountMaxInput) : null;

        $conversationQuery = Conversation::query()
            ->with(['contact', 'currentDepartment.businessHours', 'assignedUser', 'requesterUser', 'messages', 'events'])
            ->where('organization_id', $organization->id)
            ->whereBetween('created_at', [$from, $to])
            ->when($departmentIds->isNotEmpty(), fn (Builder $q) => $q->whereIn('current_department_id', $departmentIds->all()))
            ->when($attendantIds->isNotEmpty(), fn (Builder $q) => $q->whereIn('assigned_user_id', $attendantIds->all()))
            ->when($status === 'open', fn (Builder $q) => $q->where('status', '!=', 'closed'))
            ->when($status === 'closed', fn (Builder $q) => $q->where('status', 'closed'))
            ->when($conversationType === 'internal', fn (Builder $q) => $q
                ->where('origin', 'internal_portal')
                ->where(function (Builder $internalQuery) {
                    $internalQuery
                        ->whereNull('metadata->internal_request_type')
                        ->orWhere('metadata->internal_request_type', '!=', 'ticket');
                }))
            ->when($conversationType === 'external', fn (Builder $q) => $q->where('origin', '!=', 'internal_portal'))
            ->when($conversationType === 'ticket', fn (Builder $q) => $q
                ->where('origin', 'internal_portal')
                ->where('metadata->internal_request_type', 'ticket'))
            ->orderByDesc('updated_at')
            ->limit(300);

        $conversations = $conversationQuery->get();

        $messages = $conversations
            ->flatMap(fn (Conversation $conversation) => $conversation->messages)
            ->filter(fn (ConversationMessage $message) => $this->messageOccurredAt($message)?->between($from, $to) ?? false)
            ->values();

        $rows = $conversations->map(function (Conversation $conversation) {
            $sla = $this->slaService->metricsForConversation($conversation);
            $outsideHours = $conversation->currentDepartment
                && ! $this->businessHoursService->isDepartmentOpen($conversation->currentDepartment, $conversation->created_at);
            $unassigned = $conversation->status !== 'closed' && ! $conversation->assigned_user_id;

            return [
                'conversation' => $conversation,
                'sla' => $sla,
                'flags' => [
                    'unassigned' => $unassigned,
                    'outside_hours' => $outsideHours,
                    'internal' => $conversation->isInternalPortal(),
                    'ticket' => $conversation->isInternalPortal() && $conversation->internalRequestType() === 'ticket',
                ],
                'severity_score' => $this->severityScore($sla, $unassigned, $outsideHours),
            ];
        });

        $summary = $this->slaService->summarize($conversations);
        $summary['total'] = $conversations->count();
        $summary['open'] = $conversations->where('status', '!=', 'closed')->count();
        $summary['waiting'] = $conversations->where('status', 'waiting')->count();
        $summary['closed'] = $conversations->where('status', 'closed')->count();
        $summary['internal'] = $conversations->where('origin', 'internal_portal')->count();
        $summary['external'] = max(0, $summary['total'] - $summary['internal']);
        $summary['tickets'] = $conversations->filter(fn (Conversation $conversation) => $conversation->isInternalPortal() && $conversation->internalRequestType() === 'ticket')->count();
        $summary['unassigned'] = $rows->where('flags.unassigned', true)->count();
        $summary['outside_hours'] = $rows->where('flags.outside_hours', true)->count();
        $summary['outside_hours_percent'] = $summary['total'] > 0
            ? (int) round(($summary['outside_hours'] / $summary['total']) * 100)
            : 0;
        $summary['reopened'] = $conversations->filter(fn (Conversation $conversation) => collect($conversation->events)->contains('event_type', 'conversation.reopened'))->count();
        $summary['overdue_total'] = $summary['department_overdue'] + $summary['attendant_overdue'];
        $summary['at_risk_total'] = $summary['department_at_risk'] + $summary['attendant_at_risk'];

        $configuredDepartmentRows = $rows->filter(fn (array $row) => $row['sla']['department']['status'] !== 'not_configured');
        $healthyDepartmentRows = $configuredDepartmentRows->filter(fn (array $row) => in_array($row['sla']['department']['status'], ['pending', 'on_time'], true));
        $summary['sla_health_percent'] = $configuredDepartmentRows->isNotEmpty()
            ? (int) round(($healthyDepartmentRows->count() / $configuredDepartmentRows->count()) * 100)
            : null;
        $summary['critical'] = $rows->filter(fn (array $row) => $row['severity_score'] > 0)->count();
        $summary['avg_department_first_response_minutes'] = $this->averageMinutes($rows->map(fn (array $row) => $row['sla']['department']['response_at']
            ? $row['sla']['department']['elapsed_minutes']
            : null));
        $summary['avg_attendant_first_response_minutes'] = $this->averageMinutes($rows->map(fn (array $row) => $row['sla']['attendant']['response_at']
            ? $row['sla']['attendant']['elapsed_minutes']
            : null));
        $summary['avg_unassigned_minutes'] = $this->averageMinutes($rows
            ->filter(fn (array $row) => $row['flags']['unassigned'])
            ->map(fn (array $row) => $row['conversation']->created_at?->diffInMinutes(now())));
        $summary['avg_resolution_minutes'] = $this->averageMinutes($conversations
            ->filter(fn (Conversation $conversation) => $conversation->closed_at)
            ->map(fn (Conversation $conversation) => $conversation->created_at?->diffInMinutes($conversation->closed_at)));

        $departmentSummary = $conversations
            ->groupBy('current_department_id')
            ->map(function (Collection $items) {
                $first = $items->first();
                $departmentRows = $items->map(fn (Conversation $conversation) => $this->slaService->metricsForConversation($conversation)['department']);
                $configuredRows = $departmentRows->filter(fn (array $sla) => $sla['status'] !== 'not_configured');
                $healthyRows = $configuredRows->filter(fn (array $sla) => in_array($sla['status'], ['pending', 'on_time'], true));

                return [
                    'department' => $first?->currentDepartment?->name ?? 'Nao definido',
                    'total' => $items->count(),
                    'healthy_percent' => $configuredRows->isNotEmpty()
                        ? (int) round(($healthyRows->count() / $configuredRows->count()) * 100)
                        : null,
                    'avg_first_response_minutes' => $this->averageMinutes($departmentRows->map(fn (array $sla) => $sla['response_at'] ? $sla['elapsed_minutes'] : null)),
                    'overdue_department' => $items->filter(function (Conversation $conversation) {
                        return $this->slaService->metricsForConversation($conversation)['department']['status'] === 'overdue';
                    })->count(),
                    'at_risk_department' => $items->filter(function (Conversation $conversation) {
                        return $this->slaService->metricsForConversation($conversation)['department']['status'] === 'at_risk';
                    })->count(),
                    'overdue_attendant' => $items->filter(function (Conversation $conversation) {
                        return $this->slaService->metricsForConversation($conversation)['attendant']['status'] === 'overdue';
                    })->count(),
                    'unassigned' => $items->whereNull('assigned_user_id')->where('status', '!=', 'closed')->count(),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $attendantSummary = $rows
            ->filter(fn (array $row) => $row['conversation']->assigned_user_id)
            ->groupBy(fn (array $row) => $row['conversation']->assigned_user_id)
            ->map(function (Collection $items) {
                $first = $items->first();
                $attendantRows = $items->map(fn (array $row) => $row['sla']['attendant']);
                $configuredRows = $attendantRows->filter(fn (array $sla) => $sla['status'] !== 'not_configured');
                $healthyRows = $configuredRows->filter(fn (array $sla) => in_array($sla['status'], ['pending', 'on_time'], true));

                return [
                    'attendant' => $first['conversation']->assignedUser?->name ?? 'Atendente nao definido',
                    'department' => $first['conversation']->currentDepartment?->name ?? '-',
                    'total' => $items->count(),
                    'healthy_percent' => $configuredRows->isNotEmpty()
                        ? (int) round(($healthyRows->count() / $configuredRows->count()) * 100)
                        : null,
                    'overdue' => $attendantRows->where('status', 'overdue')->count(),
                    'at_risk' => $attendantRows->where('status', 'at_risk')->count(),
                    'avg_first_response_minutes' => $this->averageMinutes($attendantRows->map(fn (array $sla) => $sla['response_at'] ? $sla['elapsed_minutes'] : null)),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $outboundMessages = $messages
            ->filter(fn (ConversationMessage $message) => $message->direction === 'outbound' && $message->sender_user_id);

        $productivityUserIds = collect()
            ->merge($conversations->pluck('assigned_user_id'))
            ->merge($conversations->pluck('closed_by'))
            ->merge($outboundMessages->pluck('sender_user_id'))
            ->filter()
            ->unique()
            ->values();

        $productivityUsers = User::query()
            ->where('organization_id', $organization->id)
            ->whereIn('id', $productivityUserIds)
            ->get()
            ->keyBy('id');

        $productivityByAttendant = $productivityUserIds
            ->map(function ($userId) use ($conversations, $outboundMessages, $productivityUsers, $rows) {
                $assignedRows = $rows->filter(fn (array $row) => (int) $row['conversation']->assigned_user_id === (int) $userId);
                $closedConversations = $conversations->filter(fn (Conversation $conversation) => (int) $conversation->closed_by === (int) $userId);

                return [
                    'attendant' => $productivityUsers->get($userId)?->name ?? "Usuario #{$userId}",
                    'assigned_total' => $assignedRows->count(),
                    'open_total' => $assignedRows->filter(fn (array $row) => $row['conversation']->status !== 'closed')->count(),
                    'closed_total' => $closedConversations->count(),
                    'outbound_messages' => $outboundMessages->where('sender_user_id', $userId)->count(),
                    'avg_first_response_minutes' => $this->averageMinutes($assignedRows->map(fn (array $row) => $row['sla']['attendant']['response_at']
                        ? $row['sla']['attendant']['elapsed_minutes']
                        : null)),
                    'avg_resolution_minutes' => $this->averageMinutes($closedConversations->map(fn (Conversation $conversation) => $conversation->created_at?->diffInMinutes($conversation->closed_at))),
                ];
            })
            ->sortByDesc(fn (array $row) => $row['outbound_messages'] + $row['assigned_total'] + $row['closed_total'])
            ->values();

        $departmentTransferEvents = $conversations
            ->flatMap(fn (Conversation $conversation) => $conversation->events)
            ->where('event_type', 'conversation.transferred_department');

        $userTransferEvents = $conversations
            ->flatMap(fn (Conversation $conversation) => $conversation->events)
            ->where('event_type', 'conversation.transferred_user');

        $transferDepartmentIds = $departmentTransferEvents
            ->flatMap(fn ($event) => [$event->from_department_id, $event->to_department_id])
            ->filter()
            ->unique()
            ->values();

        $transferDepartments = Department::query()
            ->where('organization_id', $organization->id)
            ->whereIn('id', $transferDepartmentIds)
            ->pluck('name', 'id');

        $departmentTransfers = $departmentTransferEvents
            ->groupBy(fn ($event) => ($event->from_department_id ?: 'origin').'|'.($event->to_department_id ?: 'unknown'))
            ->map(function (Collection $items) use ($transferDepartments) {
                $first = $items->first();

                return [
                    'from' => $first->from_department_id ? ($transferDepartments[$first->from_department_id] ?? "Depto #{$first->from_department_id}") : 'Entrada / origem',
                    'to' => $first->to_department_id ? ($transferDepartments[$first->to_department_id] ?? "Depto #{$first->to_department_id}") : 'Nao definido',
                    'total' => $items->count(),
                ];
            })
            ->sortByDesc('total')
            ->take(10)
            ->values();

        $transferUserIds = $userTransferEvents
            ->flatMap(fn ($event) => [$event->from_user_id, $event->to_user_id])
            ->filter()
            ->unique()
            ->values();

        $transferUsers = User::query()
            ->where('organization_id', $organization->id)
            ->whereIn('id', $transferUserIds)
            ->pluck('name', 'id');

        $userTransfers = $userTransferEvents
            ->groupBy(fn ($event) => ($event->from_user_id ?: 'origin').'|'.($event->to_user_id ?: 'unknown'))
            ->map(function (Collection $items) use ($transferUsers) {
                $first = $items->first();

                return [
                    'from' => $first->from_user_id ? ($transferUsers[$first->from_user_id] ?? "Usuario #{$first->from_user_id}") : 'Fila / origem',
                    'to' => $first->to_user_id ? ($transferUsers[$first->to_user_id] ?? "Usuario #{$first->to_user_id}") : 'Nao definido',
                    'total' => $items->count(),
                ];
            })
            ->sortByDesc('total')
            ->take(10)
            ->values();

        $summary['outbound_messages'] = $outboundMessages->count();
        $summary['messages_total'] = $messages->count();
        $summary['messages_attendants'] = $messages->where('sender_type', 'attendant')->count();
        $summary['messages_customers'] = $messages->filter(fn (ConversationMessage $message) => in_array($message->sender_type, ['contact', 'requester'], true))->count();
        $summary['messages_automatic'] = $messages->where('sender_type', 'system')->count();
        $summary['department_transfers'] = $departmentTransferEvents->count();
        $summary['user_transfers'] = $userTransferEvents->count();

        $apiUsageLogs = ApiUsageLog::query()
            ->with(['conversation.contact'])
            ->where('organization_id', $organization->id)
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        $summary['api_calls'] = $apiUsageLogs->count();
        $summary['api_input_tokens'] = (int) $apiUsageLogs->sum('input_tokens');
        $summary['api_output_tokens'] = (int) $apiUsageLogs->sum('output_tokens');
        $summary['api_total_tokens'] = (int) $apiUsageLogs->sum('total_tokens');
        $summary['api_cost_usd'] = (float) $apiUsageLogs->sum('estimated_cost_usd');

        $apiUsageByDate = $apiUsageLogs
            ->groupBy(fn (ApiUsageLog $log) => $log->created_at?->format('Y-m-d'))
            ->map(function (Collection $items, $date) {
                return [
                    'date' => $date,
                    'label' => Carbon::parse($date)->format('d/m'),
                    'calls' => $items->count(),
                    'input_tokens' => (int) $items->sum('input_tokens'),
                    'output_tokens' => (int) $items->sum('output_tokens'),
                    'total_tokens' => (int) $items->sum('total_tokens'),
                    'estimated_cost_usd' => (float) $items->sum('estimated_cost_usd'),
                ];
            })
            ->sortBy('date')
            ->values();

        $volumeByDate = $conversations
            ->groupBy(fn (Conversation $conversation) => $conversation->created_at?->format('Y-m-d'))
            ->map(function (Collection $items, $date) {
                return [
                    'date' => $date,
                    'label' => Carbon::parse($date)->format('d/m'),
                    'total' => $items->count(),
                    'internal' => $items->where('origin', 'internal_portal')->count(),
                    'tickets' => $items->filter(fn (Conversation $conversation) => $conversation->isInternalPortal() && $conversation->internalRequestType() === 'ticket')->count(),
                    'closed' => $items->where('status', 'closed')->count(),
                ];
            })
            ->sortBy('date')
            ->values();

        $maxVolume = max(1, (int) $volumeByDate->max('total'));

        $criticalRows = $rows
            ->filter(fn (array $row) => $row['severity_score'] > 0)
            ->sortByDesc('severity_score')
            ->take(8)
            ->values();

        $payments = $this->buildPaymentQuery(
            $organization->id,
            $departmentIds,
            $paymentCreatedByIds,
            $productIds,
            $paymentStatuses,
            $paymentProviders,
            $paymentSearch,
            $paymentDateField,
            $from,
            $to,
            $amountMin,
            $amountMax
        )
            ->orderByDesc($this->resolvePaymentDateColumn($paymentDateField))
            ->orderByDesc('id')
            ->limit(1000)
            ->get();

        $paymentSummary = $this->summarizePayments($payments);
        $paymentStatusOptions = ConversationPayment::statusOptions();
        $paymentProviderOptions = collect($scope['departments'])
            ->pluck('payment_provider')
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn ($provider) => [$provider => Str::headline((string) $provider)])
            ->all();

        $paymentByDepartment = $payments
            ->groupBy(fn (ConversationPayment $payment) => $payment->department?->name ?? 'Departamento nao definido')
            ->map(fn (Collection $items, string $departmentName) => [
                'department' => $departmentName,
                'total' => $items->count(),
                'paid_total' => $items->where('status', 'paid')->count(),
                'pending_total' => $items->where('status', 'pending')->count(),
                'gross_amount' => (int) $items->sum('amount'),
                'paid_amount' => (int) $items->where('status', 'paid')->sum('amount'),
            ])
            ->sortByDesc('gross_amount')
            ->values();

        $paymentByProduct = $payments
            ->groupBy(fn (ConversationPayment $payment) => $payment->product_name ?: ($payment->product?->name ?? 'Produto nao informado'))
            ->map(fn (Collection $items, string $productName) => [
                'product' => $productName,
                'total' => $items->count(),
                'quantity' => (int) $items->sum('quantity'),
                'gross_amount' => (int) $items->sum('amount'),
                'paid_amount' => (int) $items->where('status', 'paid')->sum('amount'),
            ])
            ->sortByDesc('gross_amount')
            ->values();

        $paymentByProvider = $payments
            ->groupBy('provider')
            ->map(fn (Collection $items, string $provider) => [
                'provider' => Str::headline($provider),
                'total' => $items->count(),
                'paid_total' => $items->where('status', 'paid')->count(),
                'gross_amount' => (int) $items->sum('amount'),
                'paid_amount' => (int) $items->where('status', 'paid')->sum('amount'),
            ])
            ->sortByDesc('gross_amount')
            ->values();

        $attendants = $this->resolveReportUsers($organization->id, $departmentIds, $scope['allowed_department_ids']);
        $products = DepartmentPaymentProduct::query()
            ->where('organization_id', $organization->id)
            ->when($departmentIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('department_id', $departmentIds->all()))
            ->orderBy('name')
            ->get();

        return view('reports.index', [
            'rows' => $rows,
            'summary' => $summary,
            'departmentSummary' => $departmentSummary,
            'attendantSummary' => $attendantSummary,
            'productivityByAttendant' => $productivityByAttendant,
            'departmentTransfers' => $departmentTransfers,
            'userTransfers' => $userTransfers,
            'volumeByDate' => $volumeByDate,
            'maxVolume' => $maxVolume,
            'criticalRows' => $criticalRows,
            'departments' => $scope['departments'],
            'attendants' => $attendants,
            'products' => $products,
            'departmentIds' => $departmentIds,
            'attendantIds' => $attendantIds,
            'status' => $status,
            'conversationType' => $conversationType,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'apiUsageLogs' => $apiUsageLogs,
            'apiUsageByDate' => $apiUsageByDate,
            'paymentSummary' => $paymentSummary,
            'payments' => $payments,
            'paymentByDepartment' => $paymentByDepartment,
            'paymentByProduct' => $paymentByProduct,
            'paymentByProvider' => $paymentByProvider,
            'paymentStatusOptions' => $paymentStatusOptions,
            'paymentProviderOptions' => $paymentProviderOptions,
            'paymentStatuses' => $paymentStatuses,
            'paymentProviders' => $paymentProviders,
            'paymentCreatedByIds' => $paymentCreatedByIds,
            'productIds' => $productIds,
            'paymentDateField' => $paymentDateField,
            'paymentSearch' => $paymentSearch,
            'paymentAmountMin' => $amountMinInput,
            'paymentAmountMax' => $amountMaxInput,
            'reportScope' => $scope['mode'],
        ]);
    }

    public function exportPaymentsXls(Request $request): Response|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scope = $this->resolveDepartmentScope($request->user(), $organization->id);

        $departmentIds = $this->resolveSelectedDepartmentIds($request, $scope['allowed_department_ids']);
        $paymentCreatedByIds = $this->parseIdCollection($request->input('payment_created_by_ids', []));
        $productIds = $this->parseIdCollection($request->input('product_ids', []));
        $paymentStatuses = collect($request->input('payment_statuses', []))
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();
        $paymentProviders = collect($request->input('payment_providers', []))
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        $dateFrom = $request->string('date_from')->toString();
        $dateTo = $request->string('date_to')->toString();
        $paymentDateField = $request->string('payment_date_field', 'created_at')->toString();
        $paymentSearch = trim($request->string('payment_search')->toString());
        $amountMinInput = $request->string('payment_amount_min')->toString();
        $amountMaxInput = $request->string('payment_amount_max')->toString();

        $from = $dateFrom !== '' ? Carbon::parse($dateFrom)->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $dateTo !== '' ? Carbon::parse($dateTo)->endOfDay() : now()->endOfDay();
        $amountMin = $amountMinInput !== '' ? BrazilianMoney::parseToCents($amountMinInput) : null;
        $amountMax = $amountMaxInput !== '' ? BrazilianMoney::parseToCents($amountMaxInput) : null;

        $payments = $this->buildPaymentQuery(
            $organization->id,
            $departmentIds,
            $paymentCreatedByIds,
            $productIds,
            $paymentStatuses,
            $paymentProviders,
            $paymentSearch,
            $paymentDateField,
            $from,
            $to,
            $amountMin,
            $amountMax
        )
            ->orderByDesc($this->resolvePaymentDateColumn($paymentDateField))
            ->orderByDesc('id')
            ->get();

        $content = view('reports.export-payments-xls', [
            'organization' => $organization,
            'payments' => $payments,
            'generatedAt' => now(),
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'paymentDateField' => $paymentDateField,
        ])->render();

        $filename = 'relatorio-pagamentos-'.now()->format('Ymd-His').'.xls';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function downloadPagBankHomologationArtifact(Request $request, ConversationPayment $payment, string $artifact): StreamedResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scope = $this->resolveDepartmentScope($request->user(), $organization->id);
        abort_unless($payment->organization_id === $organization->id && $payment->provider === 'pagbank', 404);
        abort_if(
            $scope['allowed_department_ids']->isNotEmpty()
            && ! $scope['allowed_department_ids']->contains($payment->department_id),
            403
        );
        $artifactPaths = [
            'request' => 'request_path',
            'response' => 'response_path',
            'paid-webhook-request' => 'paid_webhook_request_path',
            'paid-webhook-response' => 'paid_webhook_response_path',
        ];
        abort_unless(array_key_exists($artifact, $artifactPaths), 404);

        $homologation = $payment->provider_payload['local_homologation'] ?? [];
        $disk = (string) ($homologation['disk'] ?? 'local');
        $path = (string) ($homologation[$artifactPaths[$artifact]] ?? '');
        abort_unless(
            $disk === 'local'
            && str_starts_with($path, 'pagbank-homologation/')
            && Storage::disk($disk)->exists($path),
            404
        );

        $reference = Str::slug((string) ($payment->external_reference ?: $payment->provider_payment_id ?: $payment->id));

        return Storage::disk($disk)->download(
            $path,
            'pagbank-'.($reference ?: $payment->id).'-'.$artifact.'.json',
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    /**
     * @param  Collection<int, int|float|null>  $minutes
     */
    private function averageMinutes($minutes): ?int
    {
        $values = $minutes
            ->filter(fn ($value) => $value !== null)
            ->values();

        return $values->isNotEmpty() ? (int) round($values->avg()) : null;
    }

    /**
     * @param  array<string, mixed>  $sla
     */
    private function severityScore(array $sla, bool $unassigned, bool $outsideHours): int
    {
        $score = 0;

        foreach (['department', 'attendant'] as $scope) {
            $status = $sla[$scope]['status'] ?? null;
            $score += match ($status) {
                'overdue' => 40,
                'late' => 25,
                'at_risk' => 15,
                default => 0,
            };
        }

        if ($unassigned) {
            $score += 12;
        }

        if ($outsideHours) {
            $score += 6;
        }

        return $score;
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && $user->canAccessReports(), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function messageOccurredAt(ConversationMessage $message): ?Carbon
    {
        return $message->received_at
            ?? $message->sent_at
            ?? $message->created_at;
    }

    /**
     * @return array{mode:string,allowed_department_ids:Collection<int, int>,departments:Collection<int, Department>}
     */
    private function resolveDepartmentScope(?User $user, int $organizationId): array
    {
        if ($user && ! $user->hasGlobalManagementAccess() && $user->managesAnyDepartment()) {
            $allowedDepartmentIds = collect($user->managedDepartmentIds($organizationId))
                ->filter()
                ->unique()
                ->values();
        } else {
            $allowedDepartmentIds = collect();
        }

        $departments = Department::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->when($allowedDepartmentIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('id', $allowedDepartmentIds->all()))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return [
            'mode' => $allowedDepartmentIds->isNotEmpty() ? 'department_manager' : 'global',
            'allowed_department_ids' => $allowedDepartmentIds,
            'departments' => $departments,
        ];
    }

    private function parseIdCollection(mixed $values): Collection
    {
        return collect(is_array($values) ? $values : [$values])
            ->map(fn ($value) => (int) $value)
            ->filter()
            ->unique()
            ->values();
    }

    private function resolveSelectedDepartmentIds(Request $request, Collection $allowedDepartmentIds): Collection
    {
        $selected = $this->parseIdCollection($request->input('department_ids', []));

        if ($allowedDepartmentIds->isNotEmpty()) {
            $selected = $selected->intersect($allowedDepartmentIds)->values();

            return $selected->isNotEmpty() ? $selected : $allowedDepartmentIds->values();
        }

        return $selected;
    }

    private function resolveReportUsers(int $organizationId, Collection $selectedDepartmentIds, Collection $allowedDepartmentIds): Collection
    {
        $departmentScope = $selectedDepartmentIds->isNotEmpty()
            ? $selectedDepartmentIds
            : $allowedDepartmentIds;

        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_RESPONSIBLE, User::ROLE_ATTENDANT])
            ->when(
                $departmentScope->isNotEmpty(),
                fn (Builder $query) => $query->where(function (Builder $innerQuery) use ($organizationId, $departmentScope) {
                    $innerQuery
                        ->whereHas('departments', fn (Builder $departmentQuery) => $departmentQuery
                            ->where('departments.organization_id', $organizationId)
                            ->whereIn('departments.id', $departmentScope->all()))
                        ->orWhereIn('id', Conversation::query()
                            ->where('organization_id', $organizationId)
                            ->whereIn('current_department_id', $departmentScope->all())
                            ->whereNotNull('assigned_user_id')
                            ->select('assigned_user_id'));
                })
            )
            ->orderBy('name')
            ->get();
    }

    private function buildPaymentQuery(
        int $organizationId,
        Collection $departmentIds,
        Collection $paymentCreatedByIds,
        Collection $productIds,
        Collection $paymentStatuses,
        Collection $paymentProviders,
        string $paymentSearch,
        string $paymentDateField,
        Carbon $from,
        Carbon $to,
        ?int $amountMin,
        ?int $amountMax
    ): Builder {
        $dateColumn = $this->resolvePaymentDateColumn($paymentDateField);

        return ConversationPayment::query()
            ->with(['department', 'conversation.contact', 'product', 'createdBy'])
            ->where('organization_id', $organizationId)
            ->when($departmentIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('department_id', $departmentIds->all()))
            ->when($paymentCreatedByIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('created_by', $paymentCreatedByIds->all()))
            ->when($productIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('product_id', $productIds->all()))
            ->when($paymentStatuses->isNotEmpty(), fn (Builder $query) => $query->whereIn('status', $paymentStatuses->all()))
            ->when($paymentProviders->isNotEmpty(), fn (Builder $query) => $query->whereIn('provider', $paymentProviders->all()))
            ->when($amountMin !== null, fn (Builder $query) => $query->where('amount', '>=', $amountMin))
            ->when($amountMax !== null, fn (Builder $query) => $query->where('amount', '<=', $amountMax))
            ->whereBetween($dateColumn, [$from, $to])
            ->when($paymentSearch !== '', function (Builder $query) use ($paymentSearch) {
                $searchTerm = '%'.str_replace(' ', '%', $paymentSearch).'%';
                $searchDigits = preg_replace('/\D+/', '', $paymentSearch) ?? '';

                $query->where(function (Builder $innerQuery) use ($searchTerm, $searchDigits) {
                    $innerQuery
                        ->where('product_name', 'like', $searchTerm)
                        ->orWhere('description', 'like', $searchTerm)
                        ->orWhere('provider_payment_id', 'like', $searchTerm)
                        ->orWhere('external_reference', 'like', $searchTerm)
                        ->orWhere('payer_snapshot', 'like', $searchTerm)
                        ->orWhereHas('conversation.contact', fn (Builder $contactQuery) => $contactQuery
                            ->where('name', 'like', $searchTerm)
                            ->orWhere('phone', 'like', $searchDigits !== '' ? '%'.$searchDigits.'%' : $searchTerm)
                            ->orWhere('email', 'like', $searchTerm));
                });
            });
    }

    private function resolvePaymentDateColumn(string $paymentDateField): string
    {
        return match ($paymentDateField) {
            'paid_at' => 'paid_at',
            'expires_at' => 'expires_at',
            default => 'created_at',
        };
    }

    /**
     * @return array<string, int|float|null>
     */
    private function summarizePayments(Collection $payments): array
    {
        $paidPayments = $payments->where('status', 'paid');
        $pendingPayments = $payments->where('status', 'pending');

        return [
            'total' => $payments->count(),
            'gross_amount' => (int) $payments->sum('amount'),
            'paid_amount' => (int) $paidPayments->sum('amount'),
            'pending_amount' => (int) $pendingPayments->sum('amount'),
            'paid_total' => $paidPayments->count(),
            'pending_total' => $pendingPayments->count(),
            'expired_total' => $payments->where('status', 'expired')->count(),
            'failed_total' => $payments->where('status', 'failed')->count(),
            'canceled_total' => $payments->where('status', 'canceled')->count(),
            'refunded_total' => $payments->where('status', 'refunded')->count(),
            'avg_ticket_amount' => $payments->isNotEmpty() ? (int) round(((int) $payments->sum('amount')) / $payments->count()) : null,
            'avg_paid_ticket_amount' => $paidPayments->isNotEmpty() ? (int) round(((int) $paidPayments->sum('amount')) / $paidPayments->count()) : null,
            'conversion_percent' => $payments->isNotEmpty() ? (float) round(($paidPayments->count() / $payments->count()) * 100, 1) : null,
        ];
    }
}
