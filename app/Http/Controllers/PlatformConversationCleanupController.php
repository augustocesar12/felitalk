<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Services\Conversations\LegacyConversationCleanup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PlatformConversationCleanupController extends Controller
{
    public function preview(Request $request, Organization $organization, LegacyConversationCleanup $cleanup)
    {
        $data = $request->validate(['cutoff_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $cutoff = $cleanup->cutoff($organization, $data['cutoff_date']);
        $count = $cleanup->candidates($organization, $cutoff)->count();
        $sample = $cleanup->candidates($organization, $cutoff)
            ->orderByDesc('last_message_at')->limit(10)->get(['id', 'status', 'created_at', 'last_message_at']);

        return view('platform.conversation-cleanup', compact('organization', 'count', 'sample', 'data'));
    }

    public function execute(Request $request, Organization $organization, LegacyConversationCleanup $cleanup): RedirectResponse
    {
        $data = $request->validate([
            'cutoff_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_count' => ['required', 'integer', 'min:1'],
            'organization_name' => ['required', 'string'],
            'current_password' => ['required', 'current_password'],
        ]);
        if ($data['organization_name'] !== $organization->name) {
            throw ValidationException::withMessages(['organization_name' => 'O nome da empresa não confere.']);
        }

        $cutoff = $cleanup->cutoff($organization, $data['cutoff_date']);
        $count = $cleanup->candidates($organization, $cutoff)->count();
        if ($count !== (int) $data['expected_count']) {
            throw ValidationException::withMessages(['expected_count' => 'A lista mudou. Gere uma nova prévia antes de executar.']);
        }

        $audit = PlatformAuditLog::create([
            'actor_id' => $request->user()->id,
            'organization_id' => $organization->id,
            'action' => 'conversations.legacy_cleanup',
            'route' => 'platform.organizations.conversations.cleanup.execute',
            'ip_address' => $request->ip(),
            'metadata' => ['cutoff_date' => $data['cutoff_date'], 'preview_count' => $count, 'status' => 'started'],
        ]);
        $processed = $cleanup->execute($organization, $cutoff, $request->user());
        $audit->forceFill([
            'http_status' => 302,
            'metadata' => ['cutoff_date' => $data['cutoff_date'], 'preview_count' => $count,
                'processed_count' => $processed, 'status' => 'completed'],
        ])->save();
        Log::info('Legacy conversation cleanup completed.', [
            'organization_id' => $organization->id,
            'user_id' => $request->user()->id,
            'cutoff_date' => $data['cutoff_date'],
            'processed_count' => $processed,
        ]);

        return redirect()->route('platform.organization', $organization)
            ->with('success', "$processed atendimentos antigos encerrados e ocultados. O histórico foi preservado."
                .($count > LegacyConversationCleanup::BATCH_SIZE ? ' Gere outra prévia para continuar a limpeza.' : ''));
    }
}
