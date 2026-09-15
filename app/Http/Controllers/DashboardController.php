<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ConversationPermissionService $permissions): View
    {
        $query = $permissions->applyVisibility(Conversation::query(), $request->user());
        $stats = (clone $query)->selectRaw("COUNT(*) AS total, COALESCE(SUM(unread_count), 0) AS unread, SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting")->first();

        return view('dashboard', [
            'stats' => $stats,
            'mine' => (clone $query)->where('assigned_user_id', $request->user()->id)->where('status', '!=', 'closed')->count(),
        ]);
    }
}
