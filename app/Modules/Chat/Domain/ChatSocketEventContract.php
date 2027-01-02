<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

/**
 * Canonical Socket.IO /chat event contract aligned with architecture/CHAT_CONTRACT.md.
 * Zero framework or database dependencies; emits PII-safe realtime payloads only.
 */
final readonly class ChatSocketEventContract
{
    public const NAMESPACE = '/chat';

    public const CLIENT_SEND = 'chat:send';

    public const CLIENT_TYPING = 'chat:typing';

    public const CLIENT_READ = 'chat:read';

    public const CLIENT_DELIVERED = 'chat:delivered';

    public const CLIENT_REACT = 'chat:react';

    public const CLIENT_EDIT = 'chat:edit';

    public const CLIENT_DELETE = 'chat:delete';

    public const SERVER_MESSAGE = 'chat:message';

    public const SERVER_MESSAGE_UPDATED = 'chat:message:updated';

    public const SERVER_MESSAGE_DELETED = 'chat:message:deleted';

    public const SERVER_TYPING = 'chat:typing';

    public const SERVER_DELIVERED = 'chat:delivered';

    public const SERVER_READ = 'chat:read';

    public const SERVER_PRESENCE_UPDATE = 'presence:update';

    public const SERVER_ERROR = 'chat:error';

    public const CLIENT_EVENTS = [
        self::CLIENT_SEND,
        self::CLIENT_TYPING,
        self::CLIENT_READ,
        self::CLIENT_DELIVERED,
        self::CLIENT_REACT,
        self::CLIENT_EDIT,
        self::CLIENT_DELETE,
    ];

    public const SERVER_EVENTS = [
        self::SERVER_MESSAGE,
        self::SERVER_MESSAGE_UPDATED,
        self::SERVER_MESSAGE_DELETED,
        self::SERVER_TYPING,
        self::SERVER_DELIVERED,
        self::SERVER_READ,
        self::SERVER_PRESENCE_UPDATE,
        self::SERVER_ERROR,
    ];

    /**
     * Build a canonical, PII-safe outbox payload for a persisted chat message.
     * Callers must emit downstream Socket.IO broadcasts only after DB commit.
     *
     * @return array{
     *     namespace: string,
     *     event: string,
     *     message_id: int,
     *     conversation_id: int,
     *     sender_id: int,
     *     client_id: string,
     *     seq: int,
     *     type: string,
     *     sent_at: string
     * }
     */
    public static function messageCreatedOutboxPayload(
        int $messageId,
        int $conversationId,
        int $senderId,
        string $clientId,
        int $seq,
        MessageType $type,
        string $sentAtIsoUtc,
    ): array {
        return [
            'namespace' => self::NAMESPACE,
            'event' => self::SERVER_MESSAGE,
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'sender_id' => $senderId,
            'client_id' => $clientId,
            'seq' => $seq,
            'type' => $type->value,
            'sent_at' => $sentAtIsoUtc,
        ];
    }

    /**
     * @return array{namespace: string, event: string, code: string, trace_id: string|null}
     */
    public static function errorPayload(string $code, ?string $traceId = null): array
    {
        return [
            'namespace' => self::NAMESPACE,
            'event' => self::SERVER_ERROR,
            'code' => $code,
            'trace_id' => $traceId,
        ];
    }
}
