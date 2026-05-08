<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TicketController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');
        abort_unless($request->user()?->canAccessTicketModule(), 403);

        $query = Conversation::query()
            ->with(['currentDepartment', 'assignedUser', 'requesterUser'])
            ->where('organization_id', $organization->id)
            ->where('origin', 'internal_portal')
            ->where('metadata->internal_request_type', 'ticket')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (! $request->user()?->isAdmin() && ! $request->user()?->isManager()) {
            $ticketDepartmentIds = $request->user()->departments()
                ->wherePivot('is_active', true)
                ->where('departments.is_ticket_department', true)
                ->pluck('departments.id')
                ->all();

            $query->whereIn('current_department_id', $ticketDepartmentIds);
        }

        $tickets = $query->get();

        return view('tickets.index', compact('tickets'));
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return Organization::query()->orderBy('id')->first();
    }
}
