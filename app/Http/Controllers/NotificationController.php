<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $notifications = $request->user()
            ->notifications()
            ->latest()
            ->paginate(20);

        return view('notifications.index', compact('notifications'));
    }

    public function open(Request $request, string $notification): RedirectResponse
    {
        $record = $request->user()
            ->notifications()
            ->where('id', $notification)
            ->firstOrFail();

        if (! $record->read_at) {
            $record->markAsRead();
        }

        $targetUrl = $record->data['url'] ?? route('notifications.index');

        return redirect()->to($targetUrl);
    }

    public function poll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['nullable', 'date'],
        ]);

        $since = isset($validated['since']) ? Carbon::parse($validated['since']) : now()->subMinute();
        $notificationsQuery = $request->user()->notifications()->latest();
        $recentNotifications = $notificationsQuery->limit(6)->get();
        $newNotifications = $request->user()
            ->unreadNotifications()
            ->where('created_at', '>', $since)
            ->latest()
            ->limit(6)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'recent_notifications' => $recentNotifications->map(fn ($notification) => $this->serializeNotification($notification))->values(),
            'new_notifications' => $newNotifications->map(fn ($notification) => $this->serializeNotification($notification))->values(),
            'polled_at' => now()->toISOString(),
        ]);
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back()->with('success', 'Notificacoes marcadas como lidas.');
    }

    private function serializeNotification(object $notification): array
    {
        return [
            'id' => $notification->id,
            'title' => $notification->data['title'] ?? 'Notificacao',
            'message' => $notification->data['message'] ?? '',
            'url' => route('notifications.open', $notification->id),
            'direct_url' => $notification->data['url'] ?? route('notifications.index'),
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at?->toISOString(),
            'category' => $notification->data['category'] ?? 'operacional',
            'tone' => $notification->data['tone'] ?? 'blue',
        ];
    }
}
