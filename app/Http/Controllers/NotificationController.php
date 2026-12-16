<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Models\ConversationMessage;
use App\Services\Notifications\AttendanceNotificationInbox;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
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

        $attendanceInbox = app(AttendanceNotificationInbox::class)->forUser($request->user());

        return view('notifications.index', compact('notifications', 'attendanceInbox'));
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
            'attendance_cursor' => ['nullable', 'integer', 'min:0'],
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

        $permissions = app(ConversationPermissionService::class);
        $newNotifications = $newNotifications->filter(function ($notification) use ($request, $permissions) {
            if (! in_array(data_get($notification->data, 'category'), ['atendimento', 'transferencia'], true) || ! data_get($notification->data, 'meta.conversation_id')) {
                return true;
            }
            $conversation = Conversation::query()->where('organization_id', $request->user()->organization_id)->find(data_get($notification->data, 'meta.conversation_id'));

            return $conversation && $permissions->canReply($request->user(), $conversation);
        })->values();

        return response()->json([
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'recent_notifications' => $recentNotifications->map(fn ($notification) => $this->serializeNotification($notification))->values(),
            'new_notifications' => $newNotifications->map(fn ($notification) => $this->serializeNotification($notification))->values(),
            'polled_at' => now()->toISOString(),
            'attendance' => $this->attendance($request, $validated['attendance_cursor'] ?? null),
            'attendance_inbox' => app(AttendanceNotificationInbox::class)->forUser($request->user()),
        ]);
    }

    /** Only generic events for conversations the current user can answer now. */
    private function attendance(Request $request, ?int $cursor): array
    {
        $user = $request->user();
        $organizationId = (int) $user->organization_id;
        $permissions = app(ConversationPermissionService::class);
        $base = ConversationChange::query()->where('organization_id', $organizationId);
        $latest = (int) (clone $base)->max('id');
        if (! $user->is_active || $user->isViewer() || ! $user->hasFeature('conversations')) {
            return ['cursor' => $latest, 'events' => [], 'unread_count' => 0];
        }
        $count = (int) $permissions->applyVisibility(Conversation::query()->where('organization_id', $organizationId), $user)->sum('unread_count');
        if ($cursor === null || $cursor > $latest) {
            return ['cursor' => $latest, 'events' => [], 'unread_count' => $count];
        }
        // A new authorized inbound message remains an event if another tab marks it read.
        $changes = (clone $base)->where('id', '>', $cursor)->where('id', '<=', $latest)->where('change', 'message.created')
            ->where('created_at', '>=', now()->subMinutes(2))->orderBy('id')->limit(100)->get();
        $messages = ConversationMessage::query()->where('organization_id', $organizationId)
            ->whereIn('id', $changes->pluck('message_id')->filter())->where('direction', 'inbound')
            ->where('sender_type', 'contact')->whereNull('deleted_at')->get()->keyBy('id');
        $conversations = Conversation::query()->where('organization_id', $organizationId)
            ->whereIn('id', $messages->pluck('conversation_id')->unique())->get()->keyBy('id');
        $events = [];
        foreach ($changes as $change) {
            $message = $messages->get($change->message_id);
            $conversation = $message ? $conversations->get($message->conversation_id) : null;
            if (! $conversation || (int) $change->conversation_id !== (int) $conversation->id
                || ! $permissions->canReply($user, $conversation)) {
                continue;
            }
            $events[(string) $message->id] = [
                'id' => 'attendance-message-'.$message->id,
                'category' => 'mensagem',
                'conversation_id' => $conversation->id,
                'direct_url' => route('conversations.show', $conversation),
                'title' => 'Nova mensagem',
                'message' => 'Você tem uma nova mensagem no atendimento.',
            ];
        }

        return [
            'cursor' => $changes->count() === 100 ? (int) $changes->last()->id : $latest,
            'events' => array_values($events),
            'unread_count' => $count,
        ];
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
            'conversation_id' => data_get($notification->data, 'meta.conversation_id'),
            'tone' => $notification->data['tone'] ?? 'blue',
        ];
    }
}
