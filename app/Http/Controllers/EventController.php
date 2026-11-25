<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Event;
use App\Models\EventCart;
use App\Models\EventManualSale;
use App\Models\EventSector;
use App\Models\EventTable;
use App\Models\EventTableActivity;
use App\Models\EventTableLock;
use App\Services\Events\EventAuthorizationService;
use App\Services\Events\EventCartService;
use App\Support\BrazilianMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EventController extends Controller
{
    public function __construct(private readonly EventAuthorizationService $authorization, private readonly EventCartService $carts) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user?->canManageEventSales(), 403);
        $events = Event::query()->withCount(['tables', 'carts'])->where('organization_id', $user->organization_id)
            ->when(! $user->hasGlobalManagementAccess(), fn ($query) => $query->where(fn ($scope) => $scope->where('available_to_all_enabled_departments', true)->orWhereHas('departments', fn ($departments) => $departments->whereIn('departments.id', $user->managedDepartmentIds($user->organization_id)))))
            ->orderByDesc('starts_at')->paginate(20);

        return view('events.index', compact('events'));
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()?->canManageEventSales(), 403);

        return view('events.form', ['event' => new Event(['lock_minutes' => 60, 'allocation_strategy' => 'contiguous_preferred', 'allow_split_tables' => true, 'available_to_all_enabled_departments' => true]), 'departments' => $this->departments($request), 'isEdit' => false]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canManageEventSales(), 403);
        $data = $this->validated($request);
        $event = DB::transaction(function () use ($request, $data) {
            $event = Event::query()->create(array_merge($data, ['organization_id' => $request->user()->organization_id]));
            $event->departments()->sync($data['available_to_all_enabled_departments'] ? [] : $this->allowedDepartmentIds($request));

            return $event;
        });

        return redirect()->route('events.show', $event)->with('success', 'Evento criado com sucesso.');
    }

    public function show(Request $request, Event $event): View
    {
        $this->authorizeEvent($request, $event);
        $event->load([
            'departments',
            'sectors.tables.locks' => fn ($query) => $query->whereIn('status', [EventTableLock::STATUS_ACTIVE, EventTableLock::STATUS_AWAITING_PAYMENT])->where('expires_at', '>', now()),
            'sectors.tables.soldPayment.contact',
            'sectors.tables.soldPayment.conversation.contact',
            'sectors.tables.manualSale.seller',
            'carts.payment',
        ]);
        $tables = $event->sectors->flatMap->tables;
        $stats = [
            'total' => $tables->count(),
            'available' => $tables->filter(fn ($table) => $this->tableStatus($table) === 'available')->count(),
            'locked' => $tables->filter(fn ($table) => $this->tableStatus($table) === 'locked')->count(),
            'awaiting_payment' => $tables->filter(fn ($table) => $this->tableStatus($table) === 'awaiting_payment')->count(),
            'sold' => $tables->filter(fn ($table) => $table->sold_payment_id || $table->manual_sale_id)->count(),
            'blocked' => $tables->where('is_blocked', true)->count(),
            'potential' => $tables->sum(fn ($table) => $table->price()),
            'sold_amount' => $event->carts->where('status', 'completed')->sum('total_amount')
                + EventManualSale::query()->where('event_id', $event->id)->where('organization_id', $event->organization_id)->sum('amount'),
            'awaiting_amount' => $event->carts->where('status', 'awaiting_payment')->sum('total_amount'),
        ];
        $activity = EventTableActivity::query()->where('organization_id', $event->organization_id)
            ->where('event_id', $event->id)->with('actor')->latest('id')->limit(100)->get()->groupBy('event_table_id');

        return view('events.show', compact('event', 'stats', 'activity'));
    }

    public function edit(Request $request, Event $event): View
    {
        $this->authorizeEvent($request, $event);
        $event->load('departments');

        return view('events.form', ['event' => $event, 'departments' => $this->departments($request), 'isEdit' => true]);
    }

    public function update(Request $request, Event $event): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $this->validated($request);
        DB::transaction(function () use ($request, $event, $data) {
            $event->update($data);
            $event->departments()->sync($data['available_to_all_enabled_departments'] ? [] : $this->allowedDepartmentIds($request));
        });
        if (in_array($event->fresh()->status, [Event::STATUS_CANCELED, Event::STATUS_FINISHED], true)) {
            $event->carts()->whereIn('status', [EventCart::STATUS_OPEN, EventCart::STATUS_CHECKOUT, EventCart::STATUS_AWAITING_PAYMENT])->get()->each(fn (EventCart $cart) => $this->carts->cancel($cart, 'event_status_'.$event->status));
        }

        return redirect()->route('events.show', $event)->with('success', 'Evento atualizado.');
    }

    public function storeSector(Request $request, Event $event): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:30', Rule::unique('event_sectors', 'code')->where('event_id', $event->id)], 'description' => ['nullable', 'string', 'max:1000'], 'price' => ['required', 'string', 'max:30'], 'capacity_per_table' => ['required', 'integer', 'min:1', 'max:100'], 'sequence' => ['nullable', 'integer', 'min:0'], 'is_active' => ['nullable', 'boolean']]);
        $event->sectors()->create(['organization_id' => $event->organization_id, 'name' => $data['name'], 'code' => Str::upper(Str::slug($data['code'], '')), 'description' => $data['description'] ?? null, 'price' => BrazilianMoney::parseToCents($data['price']), 'capacity_per_table' => $data['capacity_per_table'], 'sequence' => $data['sequence'] ?? 0, 'is_active' => $request->boolean('is_active', true)]);

        return back()->with('success', 'Setor adicionado.');
    }

    public function generateTables(Request $request, Event $event, EventSector $sector): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless($sector->event_id === $event->id, 404);
        $data = $request->validate(['prefix' => ['required', 'string', 'max:20'], 'start' => ['required', 'integer', 'min:1', 'max:99999'], 'end' => ['required', 'integer', 'gte:start', 'max:99999']]);
        abort_if(($data['end'] - $data['start']) > 1000, 422, 'Gere no maximo 1000 mesas por vez.');
        DB::transaction(function () use ($event, $sector, $data, $request) {
            for ($sequence = $data['start']; $sequence <= $data['end']; $sequence++) {
                $table = EventTable::query()->where('event_id', $event->id)->where('sector_id', $sector->id)
                    ->where('sequence', $sequence)->lockForUpdate()->first();
                $before = $table?->only(['number', 'capacity', 'is_active']);
                $attributes = ['organization_id' => $event->organization_id, 'event_id' => $event->id,
                    'sector_id' => $sector->id, 'sequence' => $sequence,
                    'number' => Str::upper($data['prefix']).'-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
                    'capacity' => $sector->capacity_per_table, 'is_active' => true];
                if ($table) {
                    if (! $table->sold_payment_id && ! $table->manual_sale_id) {
                        $table->update($attributes);
                    }
                } else {
                    $table = EventTable::query()->create($attributes);
                }
                EventTableActivity::query()->create([
                    'organization_id' => $event->organization_id, 'event_id' => $event->id,
                    'event_table_id' => $table->id, 'user_id' => $request->user()->id,
                    'action' => $before ? (($table->sold_payment_id || $table->manual_sale_id)
                        ? 'table_regeneration_skipped' : 'table_regenerated') : 'table_created',
                    'before_state' => $before,
                    'after_state' => $table->only(['number', 'capacity', 'is_active']),
                    'created_at' => now(),
                ]);
            }
        });

        return back()->with('success', 'Mesas geradas com sucesso.');
    }

    public function updateTable(Request $request, Event $event, EventTable $table): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless($table->event_id === $event->id, 404);
        $data = $request->validate(['number' => ['required', 'string', 'max:80'], 'capacity' => ['required', 'integer', 'min:1', 'max:100'], 'is_active' => ['nullable', 'boolean'], 'is_blocked' => ['nullable', 'boolean'], 'x' => ['nullable', 'numeric'], 'y' => ['nullable', 'numeric'], 'width' => ['nullable', 'numeric', 'min:20'], 'height' => ['nullable', 'numeric', 'min:20'], 'rotation' => ['nullable', 'numeric'], 'shape' => ['nullable', Rule::in(['rectangle', 'circle'])]]);
        $attributes = array_merge($data, ['is_active' => $request->boolean('is_active'), 'is_blocked' => $request->boolean('is_blocked')]);
        DB::transaction(function () use ($event, $table, $attributes, $request) {
            $table = EventTable::query()->whereKey($table->id)->where('event_id', $event->id)
                ->where('organization_id', $event->organization_id)->lockForUpdate()->firstOrFail();
            $fields = ['number', 'capacity', 'is_active', 'is_blocked', 'x', 'y', 'width', 'height', 'rotation', 'shape'];
            $before = $table->only($fields);
            $protected = $table->only(['number', 'capacity', 'is_active', 'is_blocked']);
            $table->update(($table->sold_payment_id || $table->manual_sale_id)
                ? array_merge($attributes, $protected) : $attributes);
            EventTableActivity::query()->create([
                'organization_id' => $event->organization_id, 'event_id' => $event->id,
                'event_table_id' => $table->id, 'user_id' => $request->user()->id,
                'action' => 'table_updated', 'before_state' => $before,
                'after_state' => $table->only($fields), 'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Mesa atualizada.');
    }

    public function cancelCart(Request $request, Event $event, EventCart $cart): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless($cart->event_id === $event->id, 404);
        $this->carts->cancel($cart, 'administrative_cancel', true, $request->user());

        return back()->with('success', 'Carrinho cancelado e mesas liberadas.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:5000'], 'location' => ['nullable', 'string', 'max:255'], 'starts_at' => ['required', 'date'], 'sales_start_at' => ['required', 'date'], 'sales_end_at' => ['required', 'date', 'after:sales_start_at'], 'status' => ['required', Rule::in(['draft', 'active', 'canceled', 'finished'])], 'lock_minutes' => ['required', 'integer', 'min:5', 'max:1440'], 'allocation_strategy' => ['required', Rule::in(['contiguous_required', 'contiguous_preferred', 'any_available'])], 'allow_split_tables' => ['nullable', 'boolean'], 'available_to_all_enabled_departments' => ['nullable', 'boolean'], 'department_ids' => ['nullable', 'array'], 'department_ids.*' => ['integer']]);
        $data['allow_split_tables'] = $request->boolean('allow_split_tables');
        $data['available_to_all_enabled_departments'] = $request->boolean('available_to_all_enabled_departments');
        unset($data['department_ids']);

        return $data;
    }

    private function departments(Request $request)
    {
        $user = $request->user();

        return Department::query()->where('organization_id', $user->organization_id)->where('event_table_sales_enabled', true)->when(! $user->hasGlobalManagementAccess(), fn ($q) => $q->whereIn('id', $user->managedDepartmentIds($user->organization_id)))->orderBy('name')->get();
    }

    private function allowedDepartmentIds(Request $request): array
    {
        $allowed = $this->departments($request)->pluck('id');

        return collect($request->input('department_ids', []))->map(fn ($id) => (int) $id)->intersect($allowed)->values()->all();
    }

    private function authorizeEvent(Request $request, Event $event): void
    {
        abort_unless($this->authorization->userCanManage($request->user(), $event), 403);
    }

    private function tableStatus(EventTable $table): string
    {
        if ($table->sold_payment_id || $table->manual_sale_id) {
            return 'sold';
        } if ($table->is_blocked) {
            return 'blocked';
        } $lock = $table->locks->first();
        if ($lock?->status === EventTableLock::STATUS_AWAITING_PAYMENT) {
            return 'awaiting_payment';
        } if ($lock) {
            return 'locked';
        }

        return 'available';
    }
}
