<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

use DomainException;
use InvalidArgumentException;

/**
 * Pure domain authorization and payload validation rules for Educational Chat.
 * Zero framework or database dependencies.
 */
final readonly class ChatPolicy
{
    public const INACTIVE_ASSIGNMENT_STATUSES = ['cancelled', 'expired'];

    public const MINOR_ROLES = ['minor', 'child', 'student_minor'];

    public static function assertEnabled(bool $chatEnabled): void
    {
        if (! $chatEnabled) {
            throw new DomainException('chat_disabled');
        }
    }

    public static function assertAdultRole(string $role, bool $minorsEnabled = false): void
    {
        if (in_array(strtolower(trim($role)), self::MINOR_ROLES, true) && ! $minorsEnabled) {
            throw new DomainException('chat_minors_disabled');
        }
    }

    public static function assertAssignmentParticipant(int $actorId, int $learnerId, int $teacherId): void
    {
        if ($actorId < 1 || ($actorId !== $learnerId && $actorId !== $teacherId)) {
            throw new DomainException('chat_access_denied');
        }
    }

    public static function assertAssignmentActive(string $bookingStatus): void
    {
        if (in_array(strtolower(trim($bookingStatus)), self::INACTIVE_ASSIGNMENT_STATUSES, true)) {
            throw new DomainException('chat_assignment_inactive');
        }
    }

    public static function assertCanSend(ConversationStatus $status): void
    {
        if (! $status->allowsSending()) {
            throw new DomainException('chat_conversation_read_only');
        }
    }

    /**
     * Validate a client-supplied message type and payload shape.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function validateClientMessage(string $rawType, ?string $body, array $payload, int $maxBodyLength): MessageType
    {
        if (MessageType::isUnsupportedMediaType($rawType)) {
            throw new InvalidArgumentException('chat_media_disabled');
        }

        $type = MessageType::tryFrom($rawType);
        if ($type === null || ! $type->isClientAllowed()) {
            throw new DomainException('chat_message_type_forbidden');
        }

        $trimmedBody = $body !== null ? trim($body) : null;
        if ($trimmedBody !== null && mb_strlen($trimmedBody) > $maxBodyLength) {
            throw new InvalidArgumentException('chat_invalid_message_body');
        }

        if ($type === MessageType::Text && ($trimmedBody === null || $trimmedBody === '')) {
            throw new InvalidArgumentException('chat_invalid_message_body');
        }

        if ($type === MessageType::AyahRef) {
            self::assertValidAyahRange($payload);
        }

        if ($type === MessageType::Recitation) {
            $submissionId = isset($payload['submission_id']) ? (int) $payload['submission_id'] : 0;
            if ($submissionId < 1) {
                throw new InvalidArgumentException('chat_invalid_ayah_ref');
            }
            self::assertValidAyahRange($payload);
        }

        if ($type === MessageType::Homework) {
            $taskId = isset($payload['task_id']) ? (int) $payload['task_id'] : 0;
            if ($taskId < 1) {
                throw new InvalidArgumentException('chat_invalid_message_body');
            }
        }

        if ($type === MessageType::LessonSummary) {
            $reportId = isset($payload['report_id']) ? (int) $payload['report_id'] : 0;
            $lessonId = isset($payload['lesson_id']) ? (int) $payload['lesson_id'] : 0;
            if ($reportId < 1 || $lessonId < 1) {
                throw new InvalidArgumentException('chat_invalid_message_body');
            }
        }

        return $type;
    }

    /** @param array<string, mixed> $payload */
    public static function assertValidAyahRange(array $payload): void
    {
        $surah = isset($payload['surah']) && is_int($payload['surah']) ? $payload['surah'] : 0;
        $from = isset($payload['from_ayah']) && is_int($payload['from_ayah']) ? $payload['from_ayah'] : 0;
        $to = isset($payload['to_ayah']) && is_int($payload['to_ayah']) ? $payload['to_ayah'] : 0;

        if ($surah < 1 || $surah > 114 || $from < 1 || $to < $from) {
            throw new InvalidArgumentException('chat_invalid_ayah_ref');
        }
    }

    public static function clampReadCursor(int $currentReadSeq, int $requestedReadSeq, int $conversationLastSeq): int
    {
        if ($requestedReadSeq < 0) {
            throw new InvalidArgumentException('chat_invalid_read_cursor');
        }

        $bounded = min($requestedReadSeq, $conversationLastSeq);

        return max($currentReadSeq, $bounded);
    }

    public static function assertSameConversationReply(int $targetConversationId, int $expectedConversationId): void
    {
        if ($targetConversationId !== $expectedConversationId) {
            throw new InvalidArgumentException('chat_invalid_reply_target');
        }
    }

    public static function assertNoCursorConflict(?int $beforeSeq, ?int $afterSeq): void
    {
        if ($beforeSeq !== null && $afterSeq !== null) {
            throw new InvalidArgumentException('chat_mutually_exclusive_cursors');
        }
    }
}
