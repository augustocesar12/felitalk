<?php

namespace App\Http\Controllers;

use App\Exceptions\AIFeatureUnavailable;
use App\Models\Conversation;
use App\Services\AI\AIService;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class ConversationAIController extends Controller
{
    public function __construct(private readonly AIService $ai, private readonly ConversationPermissionService $permissions) {}

    public function __invoke(Request $request, Conversation $conversation, string $feature): JsonResponse
    {
        abort_unless($this->permissions->canView($request->user(), $conversation), 403);
        abort_unless(in_array($feature, ['summary', 'intent', 'topic', 'reply', 'opportunity'], true), 404);
        try {
            $result = match ($feature) {
                'summary' => $this->ai->summarizeConversation($conversation, $request->user()),
                'intent' => $this->ai->classifyIntent($conversation, $request->user()),
                'topic' => $this->ai->detectTopic($conversation, $request->user()),
                'reply' => $this->ai->suggestReply($conversation, $request->user()),
                'opportunity' => $this->ai->detectOpportunity($conversation, $request->user()),
            };

            return response()->json(['result' => $result, 'requires_human_confirmation' => in_array($feature, ['reply', 'topic', 'opportunity'], true)]);
        } catch (AIFeatureUnavailable $exception) {
            return response()->json(['message' => $exception->getMessage(), 'code' => $exception->reason], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'A IA não conseguiu concluir esta análise. O atendimento continua disponível.', 'code' => 'ai_unavailable'], 502);
        }
    }
}
