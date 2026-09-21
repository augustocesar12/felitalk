<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Meeting;
use App\Services\Meetings\MeetingAccess;
use App\Services\Meetings\MeetingManager;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

final class MeetingController extends Controller
{
    public function __construct(
        private readonly MeetingAccess $access,
        private readonly MeetingManager $manager,
        private readonly ConversationPermissionService $permissions,
    ) {}

    public function store(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorizeConversation($request, $conversation);
        $request->validate(['idempotency_key' => ['nullable', 'uuid']]);
        $key = (string) ($request->input('idempotency_key') ?: Str::uuid());
        try {
            $meeting = $this->manager->create($conversation, $request->user(), $key);
            if ($meeting->status === 'failed') {
                return back()->withErrors(['meeting' => 'A criação da videochamada falhou. Inicie uma nova tentativa.']);
            }
            if (! $meeting->guest_url) {
                return back()->with('warning', 'Reunião criada; aguarde o link do convidado antes de enviar o convite.');
            }
            if ($meeting->wasRecentlyCreated) {
                $this->manager->invite($meeting, $request->user());
            }

            return back()->with('success', 'Videochamada criada e convite enviado.');
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['meeting' => 'Não foi possível criar ou enviar o convite. Consulte o estado da reunião antes de tentar novamente.']);
        }
    }

    public function invite(Request $request, Conversation $conversation, Meeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $conversation, $meeting);
        try {
            $this->manager->invite($meeting, $request->user());

            return back()->with('success', 'Convite enviado.');
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['meeting' => 'Não foi possível enviar o convite.']);
        }
    }

    public function end(Request $request, Conversation $conversation, Meeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $conversation, $meeting);
        try {
            $this->manager->end($meeting);

            return back()->with('success', 'Videochamada encerrada.');
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['meeting' => 'Não foi possível encerrar a videochamada.']);
        }
    }

    public function refresh(Request $request, Conversation $conversation, Meeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $conversation, $meeting);
        try {
            $this->manager->refresh($meeting);

            return back()->with('success', 'Estado da videochamada atualizado.');
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['meeting' => 'Não foi possível consultar o estado da videochamada agora.']);
        }
    }

    private function authorizeConversation(Request $request, Conversation $conversation): void
    {
        abort_unless($request->user()?->organization_id === $conversation->organization_id
            && $this->access->enabled($request->user()->organization)
            && $this->permissions->canReply($request->user(), $conversation), 403);
    }

    private function authorizeMeeting(Request $request, Conversation $conversation, Meeting $meeting): void
    {
        $this->authorizeConversation($request, $conversation);
        abort_unless($meeting->organization_id === $conversation->organization_id
            && $meeting->conversation_id === $conversation->id, 404);
    }
}
