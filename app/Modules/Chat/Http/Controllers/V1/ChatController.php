<?php

declare(strict_types=1);

namespace App\Modules\Chat\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Modules\Chat\Http\Requests\ListConversationsRequest;
use App\Modules\Chat\Http\Requests\ListMessagesRequest;
use App\Modules\Chat\Http\Requests\ProvisionConversationRequest;
use App\Modules\Chat\Http\Requests\ReportChatMessageRequest;
use App\Modules\Chat\Http\Requests\SendChatMessageRequest;
use App\Modules\Chat\Http\Requests\UpdateConversationPreferencesRequest;
use App\Modules\Chat\Infrastructure\Services\ChatService;
use Illuminate\Http\JsonResponse;

final class ChatController
{
    public function index(ListConversationsRequest $request, ChatService $chat): JsonResponse
    {
        $v = $request->validated();

        return response()->json($chat->listConversations(
            actor: $request->user(),
            filter: (string) ($v['filter'] ?? 'all'),
            search: $v['search'] ?? null,
            cursor: $v['cursor'] ?? null,
            limit: (int) ($v['limit'] ?? 20),
        ));
    }

    public function store(ProvisionConversationRequest $request, ChatService $chat): JsonResponse
    {
        $result = $chat->provisionConversation(
            actor: $request->user(),
            assignmentId: (int) $request->validated('assignment_id'),
        );

        return response()->json(['data' => $result['conversation']], $result['created'] ? 201 : 200);
    }

    public function messages(ListMessagesRequest $request, string $conversationId, ChatService $chat): JsonResponse
    {
        if (! ctype_digit($conversationId)) {
            throw ApiException::notFound(__('chat.conversation_not_found'));
        }

        $v = $request->validated();

        return response()->json($chat->listMessages(
            actor: $request->user(),
            conversationId: (int) $conversationId,
            beforeSeq: isset($v['before_seq']) ? (int) $v['before_seq'] : null,
            afterSeq: isset($v['after_seq']) ? (int) $v['after_seq'] : null,
            limit: (int) ($v['limit'] ?? 30),
        ));
    }

    public function sendMessage(SendChatMessageRequest $request, string $conversationId, ChatService $chat): JsonResponse
    {
        if (! ctype_digit($conversationId)) {
            throw ApiException::notFound(__('chat.conversation_not_found'));
        }

        $v = $request->validated();
        $result = $chat->sendMessage(
            actor: $request->user(),
            conversationId: (int) $conversationId,
            clientId: (string) $v['client_id'],
            rawType: (string) $v['type'],
            body: $v['body'] ?? null,
            payload: is_array($v['payload'] ?? null) ? $v['payload'] : [],
            replyToId: isset($v['reply_to_id']) ? (int) $v['reply_to_id'] : null,
        );

        return response()->json(['data' => $result['message']], $result['replayed'] ? 200 : 201);
    }

    public function updatePreferences(UpdateConversationPreferencesRequest $request, string $conversationId, ChatService $chat): JsonResponse
    {
        if (! ctype_digit($conversationId)) {
            throw ApiException::notFound(__('chat.conversation_not_found'));
        }

        return response()->json(['data' => $chat->updatePreferences(
            actor: $request->user(),
            conversationId: (int) $conversationId,
            changes: $request->validated(),
        )]);
    }

    public function reportMessage(ReportChatMessageRequest $request, string $messageId, ChatService $chat): JsonResponse
    {
        if (! ctype_digit($messageId)) {
            throw ApiException::notFound(__('chat.message_not_found'));
        }

        $v = $request->validated();

        return response()->json(['data' => $chat->reportMessage(
            actor: $request->user(),
            messageId: (int) $messageId,
            reason: (string) $v['reason'],
            detail: $v['detail'] ?? null,
        )], 201);
    }
}
