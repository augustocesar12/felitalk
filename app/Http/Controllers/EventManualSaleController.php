<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Event;
use App\Models\EventTable;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use App\Services\Events\ManualEventTableSaleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

final class EventManualSaleController extends Controller
{
    public function __construct(private readonly ManualEventTableSaleService $sales) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user?->hasFeature('events') && $user->canAccessManualEventSales(), 403);
        $events = Event::query()->where('organization_id', $user->organization_id)
            ->where('status', Event::STATUS_ACTIVE)->orderBy('starts_at')->get()
            ->filter(fn (Event $event) => $this->allowedDepartments($request, $event)->isNotEmpty());

        return view('events.sales.index', compact('events'));
    }

    public function show(Request $request, Event $event): View
    {
        $departments = $this->allowedDepartments($request, $event);
        abort_if($departments->isEmpty(), 403);
        $event->load(['sectors.tables' => fn ($query) => $query->with([
            'manualSale.seller',
            'locks' => fn ($query) => $query->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])
                ->where('expires_at', '>', now()),
        ])]);
        $activity = EventTableActivity::query()->where('organization_id', $event->organization_id)
            ->where('event_id', $event->id)->with('actor')->latest('id')->limit(100)->get()->groupBy('event_table_id');

        return view('events.sales.show', compact('event', 'departments', 'activity'));
    }

    public function store(Request $request, Event $event, EventTable $table): RedirectResponse
    {
        abort_unless($table->event_id === $event->id && $table->organization_id === $event->organization_id, 404);
        $departments = $this->allowedDepartments($request, $event);
        abort_if($departments->isEmpty(), 403);
        $data = $request->validate([
            'department_id' => ['required', 'integer', Rule::in($departments->pluck('id')->all())],
            'buyer_name' => ['required', 'string', 'max:255'],
            'buyer_phone' => ['nullable', 'string', 'max:30'],
            'payment_method' => ['required', Rule::in(['cash', 'external_pix', 'card_terminal'])],
            'payment_reference' => ['nullable', 'string', 'min:4', 'max:100',
                Rule::requiredIf(fn () => $request->input('payment_method') !== 'cash')],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payment_received' => ['accepted'],
        ]);
        $department = $departments->firstWhere('id', (int) $data['department_id']);
        try {
            $this->sales->sell($event, $table, $department, $request->user(), $data);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['table' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('events.sales.show', $event)->with('success', 'Venda manual registrada.');
    }

    private function allowedDepartments(Request $request, Event $event)
    {
        $user = $request->user();
        if (! $user || ! $user->hasFeature('events') || $user->organization_id !== $event->organization_id) {
            return collect();
        }

        return Department::query()->where('organization_id', $user->organization_id)
            ->where('event_table_sales_enabled', true)->orderBy('name')->get()
            ->filter(fn (Department $department) => $user->canAccessManualEventSales($department->id)
                && $event->authorizesDepartment($department))->values();
    }
}
