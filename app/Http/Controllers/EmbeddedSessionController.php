<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\EmbeddedSession;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EmbeddedSessionController extends Controller
{
    public function store(Request $request, ConversationPermissionService $permissions)
    {
        $app = $request->attributes->get('integration_application');
        abort_unless(in_array('read', $app->permissions ?? [], true), 403);
        $data = $request->validate([
            'external_user_id' => ['required', 'string', 'max:150'],
            'conversation_id' => ['required', 'integer'],
            'parent_origin' => ['required', 'string', Rule::in($app->allowed_origins ?? [])],
            'context' => ['sometimes', 'array', 'max:12'],
            'context.*' => ['array:label,value'],
            'context.*.label' => ['required', 'string', 'max:60'],
            'context.*.value' => ['required', 'string', 'max:300'],
        ]);
        $identity = $app->identities()->with('user')->where('external_user_id', $data['external_user_id'])
            ->where('is_active', true)->firstOrFail();
        $conversation = Conversation::where('organization_id', $app->organization_id)->findOrFail($data['conversation_id']);
        abort_unless($identity->user?->is_active && $identity->user->organization_id === $app->organization_id
            && $permissions->canView($identity->user, $conversation), 403);
        $token = Str::random(64);
        $grant = EmbeddedSession::create([
            'integration_identity_id' => $identity->id,
            'conversation_id' => $conversation->id,
            'token_hash' => hash('sha256', $token),
            'parent_origin' => $data['parent_origin'],
            'context' => $data['context'] ?? [],
            'exchange_expires_at' => now()->addSeconds(60),
            'expires_at' => now()->addHour(),
        ]);

        return response()->json([
            'url' => route('embed.access', $token),
            'exchange_expires_in' => 60,
            'session_expires_at' => $grant->expires_at->toIso8601String(),
            'conversation_id' => $conversation->id,
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function exchange(Request $request, string $token)
    {
        $grant = DB::transaction(function () use ($token) {
            $grant = EmbeddedSession::where('token_hash', hash('sha256', $token))->lockForUpdate()->firstOrFail();
            abort_unless(! $grant->consumed_at && $grant->exchange_expires_at->isFuture(), 410, 'Link expirado ou já utilizado.');
            $grant->update(['consumed_at' => now()]);

            return $grant;
        });
        $request->session()->regenerate();
        $grants = $request->session()->get('embedded_grants', []);
        $grants[$grant->id] = true;
        $request->session()->put('embedded_grants', array_slice($grants, -10, null, true));

        return redirect()->route('embed.conversations.show', [$grant->id, $grant->conversation_id])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "frame-ancestors 'self' ".$grant->parent_origin);
    }
}
