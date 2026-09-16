<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $organizationId = $request->user()->organization_id;
        $query = Conversation::query()->where('organization_id', $organizationId);
        $stats = (clone $query)->selectRaw("COUNT(*) AS total, COALESCE(SUM(unread_count), 0) AS unread, SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting, SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count, SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_count, SUM(CASE WHEN status != 'closed' AND assigned_user_id IS NULL THEN 1 ELSE 0 END) AS unassigned")->first();
        $today = now()->startOfDay();

        return view('dashboard', [
            'stats' => $stats,
            'newToday' => (clone $query)->where('created_at', '>=', $today)->count(),
            'messagesToday' => ConversationMessage::query()->where('organization_id', $organizationId)->where('created_at', '>=', $today)->count(),
            'activeChannels' => WhatsappInstance::query()->where('organization_id', $organizationId)->where('is_active', true)->where('status', 'connected')->count(),
            'recentConversations' => (clone $query)->with('contact:id,name')->orderByDesc('last_message_at')->orderByDesc('id')->limit(6)->get(['id', 'contact_id', 'status', 'last_message_at']),
        ]);
    }
}
