<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Services;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Chat\Domain\ChatPolicy;
use App\Modules\Chat\Domain\ChatSocketEventContract;
use App\Modules\Chat\Domain\ConversationStatus;
use App\Modules\Chat\Domain\ReportReason;
use App\Modules\Chat\Domain\ReportStatus;
use App\Modules\Chat\Infrastructure\Models\ChatMessage;
use App\Modules\Chat\Infrastructure\Models\ChatMessageReport;
use App\Modules\Chat\Infrastructure\Models\Conversation;
use App\Modules\Chat\Infrastructure\Models\ConversationParticipant;
use App\Services\Outbox\TransactionalOutboxService;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

final readonly class ChatService
{
    public function __construct(
        private LessonBookingAccess $bookings,
        private TransactionalOutboxService $outbox,
    ) {}

    /** @return array{conversation: array<string, mixed>, created: bool} */
    public function provisionConversation(User $actor, int $assignmentId): array
    {
        $this->guardEnabledAndAdult($actor);

        $booking = $this->bookings->findBooking($assignmentId);
        if ($booking === null) {
            throw ApiException::notFound(__('chat.assignment_not_found'));
        }

        try {
            ChatPolicy::assertAssignmentParticipant((int) $actor->id, (int) $booking['learner_id'], (int) $booking['teacher_id']);
            ChatPolicy::assertAssignmentActive((string) $booking['status']);
        } catch (DomainException $e) {
            throw $this->mapDomainError($e);
        }

        $counterpartId = (int) $actor->id === (int) $booking['learner_id']
            ? (int) $booking['teacher_id']
            : (int) $booking['learner_id'];
        $counterpart = User::query()->select(['id', 'name', 'role'])->find($counterpartId);
        if ($counterpart !== null) {
            try {
                ChatPolicy::assertAdultRole((string) $counterpart->role, (bool) config('chat.minors_enabled', false));
            } catch (DomainException $e) {
                throw $this->mapDomainError($e);
            }
        }

        $existing = Conversation::query()->where('assignment_id', $assignmentId)->first();
        if ($existing !== null) {
            $participant = ConversationParticipant::query()
                ->where('conversation_id', $existing->id)
                ->where('user_id', $actor->id)
                ->firstOrFail();

            return ['conversation' => $this->presentConversation($existing, $participant, $actor, $booking), 'created' => false];
        }

        try {
            $created = ResilientTransaction::run(function () use ($booking, $assignmentId, $actor): Conversation {
                $conversation = Conversation::query()->create([
                    'assignment_id' => $assignmentId,
                    'learner_id' => (int) $booking['learner_id'],
                    'teacher_id' => (int) $booking['teacher_id'],
                    'status' => ConversationStatus::Active->value,
                    'last_seq' => 0,
                ]);

                ConversationParticipant::query()->create([
                    'conversation_id' => $conversation->id,
                    'user_id' => (int) $booking['learner_id'],
                    'role' => 'learner',
                ]);
                ConversationParticipant::query()->create([
                    'conversation_id' => $conversation->id,
                    'user_id' => (int) $booking['teacher_id'],
                    'role' => 'teacher',
                ]);

                AuditEvent::query()->create([
                    'actor_id' => $actor->id,
                    'subject_type' => 'conversation',
                    'subject_id' => (string) $conversation->id,
                    'action' => 'chat.conversation_provisioned',
                    'purpose' => 'Educational chat conversation provisioned for verified assignment',
                    'metadata' => ['assignment_id' => $assignmentId],
                ]);

                $this->outbox->record(
                    'chat.conversation_provisioned',
                    'conversation',
                    (string) $conversation->id,
                    ['conversation_id' => (int) $conversation->id, 'assignment_id' => $assignmentId],
                    ['idempotency_key' => "chat-conv-{$assignmentId}"],
                );

                return $conversation;
            });
        } catch (QueryException $e) {
            if (! $this->isDuplicateKeyError($e)) {
                throw $e;
            }
            $created = Conversation::query()->where('assignment_id', $assignmentId)->firstOrFail();
            $participant = ConversationParticipant::query()
                ->where('conversation_id', $created->id)
                ->where('user_id', $actor->id)
                ->firstOrFail();

            return ['conversation' => $this->presentConversation($created, $participant, $actor, $booking), 'created' => false];
        }

        $participant = ConversationParticipant::query()
            ->where('conversation_id', $created->id)
            ->where('user_id', $actor->id)
            ->firstOrFail();

        return ['conversation' => $this->presentConversation($created, $participant, $actor, $booking), 'created' => true];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: string|null, has_more: bool}}
     */
    public function listConversations(User $actor, string $filter = 'all', ?string $search = null, ?string $cursor = null, int $limit = 20): array
    {
        $this->guardEnabledAndAdult($actor);

        $safeLimit = max(1, min($limit, max(1, (int) config('chat.max_page_limit', 50))));
        $query = Conversation::query()
            ->join('conversation_participants as cp', function ($join) use ($actor): void {
                $join->on('cp.conversation_id', '=', 'conversations.id')
                    ->where('cp.user_id', '=', $actor->id);
            })
            ->select('conversations.*')
            ->orderByDesc('conversations.id');

        if ($cursor !== null && ctype_digit($cursor)) {
            $query->where('conversations.id', '<', (int) $cursor);
        }

        if ($filter === 'unread') {
            $query->whereColumn('conversations.last_seq', '>', 'cp.last_read_seq');
        } elseif ($filter === 'pinned') {
            $query->whereNotNull('cp.pinned_at');
        }

        if ($search !== null && trim($search) !== '') {
            $like = '%'.addcslashes(trim($search), '%_\\').'%';
            $matchingIds = User::query()
                ->where('name', 'like', $like)
                ->pluck('id')
                ->all();
            if ($matchingIds === []) {
                return ['data' => [], 'meta' => ['next_cursor' => null, 'has_more' => false]];
            }
            $query->where(function ($sub) use ($actor, $matchingIds): void {
                $sub->where(function ($q) use ($actor, $matchingIds): void {
                    $q->where('conversations.learner_id', $actor->id)
                        ->whereIn('conversations.teacher_id', $matchingIds);
                })->orWhere(function ($q) use ($actor, $matchingIds): void {
                    $q->where('conversations.teacher_id', $actor->id)
                        ->whereIn('conversations.learner_id', $matchingIds);
                });
            });
        }

        $rows = $query->limit($safeLimit + 1)->get();
        $hasMore = $rows->count() > $safeLimit;
        $pageRows = $rows->take($safeLimit)->values();

        $participants = ConversationParticipant::query()
            ->where('user_id', $actor->id)
            ->whereIn('conversation_id', $pageRows->pluck('id')->all())
            ->get()
            ->keyBy('conversation_id');

        $data = [];
        foreach ($pageRows as $conversation) {
            $participant = $participants->get($conversation->id);
            if ($participant === null) {
                continue;
            }
            $booking = $this->bookings->findBooking((int) $conversation->assignment_id);
            $data[] = $this->presentConversation($conversation, $participant, $actor, $booking);
        }

        $last = $pageRows->last();

        return [
            'data' => $data,
            'meta' => [
                'next_cursor' => $hasMore && $last !== null ? (string) $last->id : null,
                'has_more' => $hasMore,
            ],
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: int|null, has_more: bool}}
     */
    public function listMessages(User $actor, int $conversationId, ?int $beforeSeq = null, ?int $afterSeq = null, int $limit = 30): array
    {
        $this->guardEnabledAndAdult($actor);
        [$conversation, $participant] = $this->loadAuthorizedMember($actor, $conversationId);

        try {
            ChatPolicy::assertNoCursorConflict($beforeSeq, $afterSeq);
        } catch (InvalidArgumentException $e) {
            throw ApiException::validation(['cursor' => [__('chat.mutually_exclusive_cursors')]]);
        }

        $safeLimit = max(1, min($limit, max(1, (int) config('chat.max_page_limit', 50))));
        $query = ChatMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('seq', '>', (int) $participant->hidden_before_seq);

        if ($afterSeq !== null) {
            $query->where('seq', '>', $afterSeq)->orderBy('seq');
            $rows = $query->limit($safeLimit + 1)->get();
            $hasMore = $rows->count() > $safeLimit;
            $messages = $rows->take($safeLimit)->values();
            $nextCursor = $hasMore && $messages->isNotEmpty() ? (int) $messages->last()->seq : null;
        } else {
            if ($beforeSeq !== null) {
                $query->where('seq', '<', $beforeSeq);
            }
            $query->orderByDesc('seq');
            $rows = $query->limit($safeLimit + 1)->get();
            $hasMore = $rows->count() > $safeLimit;
            $messages = $rows->take($safeLimit)->reverse()->values();
            $nextCursor = $hasMore && $messages->isNotEmpty() ? (int) $messages->first()->seq : null;
        }

        return [
            'data' => $messages->map(fn (ChatMessage $m): array => $this->presentMessage($m))->values()->all(),
            'meta' => [
                'next_cursor' => $nextCursor,
                'has_more' => $hasMore,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{message: array<string, mixed>, replayed: bool}
     */
    public function sendMessage(
        User $actor,
        int $conversationId,
        string $clientId,
        string $rawType,
        ?string $body,
        array $payload = [],
        ?int $replyToId = null,
    ): array {
        $this->guardEnabledAndAdult($actor);
        [$conversation] = $this->loadAuthorizedMember($actor, $conversationId);

        $status = ConversationStatus::tryFrom((string) $conversation->status) ?? ConversationStatus::Archived;
        try {
            ChatPolicy::assertCanSend($status);
            $type = ChatPolicy::validateClientMessage($rawType, $body, $payload, (int) config('chat.max_body_length', 2000));
        } catch (DomainException $e) {
            throw $this->mapDomainError($e);
        } catch (InvalidArgumentException $e) {
            throw ApiException::validation(['message' => [__('chat.'.str_replace('chat_', '', $e->getMessage()))]]);
        }

        $normalizedBody = $body !== null ? trim($body) : null;
        if ($normalizedBody === '') {
            $normalizedBody = null;
        }

        return ResilientTransaction::run(function () use ($actor, $conversationId, $clientId, $type, $normalizedBody, $payload, $replyToId): array {
            $locked = Conversation::query()->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $lockedStatus = ConversationStatus::tryFrom((string) $locked->status) ?? ConversationStatus::Archived;
            if (! $lockedStatus->allowsSending()) {
                throw ApiException::conflict(__('chat.conversation_read_only'));
            }

            $existing = ChatMessage::query()
                ->where('conversation_id', $locked->id)
                ->where('sender_id', $actor->id)
                ->where('client_id', $clientId)
                ->first();

            if ($existing !== null) {
                $sameContent = $existing->type === $type->value
                    && $existing->body === $normalizedBody
                    && ($existing->payload ?? []) == $payload
                    && $existing->reply_to_id === $replyToId;

                if (! $sameContent) {
                    throw ApiException::conflict(__('chat.client_id_conflict'));
                }

                return ['message' => $this->presentMessage($existing), 'replayed' => true];
            }

            if ($replyToId !== null) {
                $target = ChatMessage::query()->whereKey($replyToId)->first();
                if ($target === null) {
                    throw ApiException::validation(['reply_to_id' => [__('chat.invalid_reply_target')]]);
                }
                try {
                    ChatPolicy::assertSameConversationReply((int) $target->conversation_id, (int) $locked->id);
                } catch (InvalidArgumentException) {
                    throw ApiException::validation(['reply_to_id' => [__('chat.invalid_reply_target')]]);
                }
            }

            $nextSeq = (int) $locked->last_seq + 1;
            $locked->update(['last_seq' => $nextSeq]);

            $message = ChatMessage::query()->create([
                'conversation_id' => $locked->id,
                'sender_id' => $actor->id,
                'client_id' => $clientId,
                'seq' => $nextSeq,
                'type' => $type->value,
                'body' => $normalizedBody,
                'payload' => $payload,
                'reply_to_id' => $replyToId,
                'version' => 1,
            ]);

            $this->outbox->record(
                'chat.message_created',
                'chat_message',
                (string) $message->id,
                ChatSocketEventContract::messageCreatedOutboxPayload(
                    messageId: (int) $message->id,
                    conversationId: (int) $locked->id,
                    senderId: (int) $actor->id,
                    clientId: $clientId,
                    seq: $nextSeq,
                    type: $type,
                    sentAtIsoUtc: ($message->created_at ?? now()->utc())->toIso8601String(),
                ),
                ['idempotency_key' => "chat-msg-{$locked->id}-{$nextSeq}"],
            );

            return ['message' => $this->presentMessage($message), 'replayed' => false];
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function updatePreferences(User $actor, int $conversationId, array $changes): array
    {
        $this->guardEnabledAndAdult($actor);
        [$conversation] = $this->loadAuthorizedMember($actor, $conversationId);

        $updatedParticipant = ResilientTransaction::run(function () use ($actor, $conversation, $changes): ConversationParticipant {
            $lockedConv = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $participant = ConversationParticipant::query()
                ->where('conversation_id', $lockedConv->id)
                ->where('user_id', $actor->id)
                ->lockForUpdate()
                ->firstOrFail();

            $updates = [];
            if (array_key_exists('pinned', $changes)) {
                $updates['pinned_at'] = $changes['pinned'] ? now()->utc() : null;
            }
            if (array_key_exists('muted_until', $changes)) {
                $updates['muted_until'] = $changes['muted_until'] !== null
                    ? new DateTimeImmutable((string) $changes['muted_until'])
                    : null;
            }
            if (array_key_exists('last_read_seq', $changes) && $changes['last_read_seq'] !== null) {
                try {
                    $updates['last_read_seq'] = ChatPolicy::clampReadCursor(
                        (int) $participant->last_read_seq,
                        (int) $changes['last_read_seq'],
                        (int) $lockedConv->last_seq,
                    );
                } catch (InvalidArgumentException) {
                    throw ApiException::validation(['last_read_seq' => [__('chat.invalid_read_cursor')]]);
                }
            }

            if ($updates !== []) {
                $participant->update($updates);
            }

            return $participant->fresh();
        });

        $booking = $this->bookings->findBooking((int) $conversation->assignment_id);

        return $this->presentConversation($conversation->fresh(), $updatedParticipant, $actor, $booking);
    }

    /** @return array{report_id: int, status: string} */
    public function reportMessage(User $actor, int $messageId, string $reason, ?string $detail = null): array
    {
        $this->guardEnabledAndAdult($actor);

        if (! in_array($reason, ReportReason::values(), true)) {
            throw ApiException::validation(['reason' => [__('chat.message_type_forbidden')]]);
        }

        $message = ChatMessage::query()->whereKey($messageId)->first();
        if ($message === null) {
            throw ApiException::notFound(__('chat.message_not_found'));
        }

        $this->loadAuthorizedMember($actor, (int) $message->conversation_id);

        try {
            $report = ResilientTransaction::run(function () use ($actor, $message, $reason, $detail): ChatMessageReport {
                $report = ChatMessageReport::query()->create([
                    'message_id' => $message->id,
                    'conversation_id' => $message->conversation_id,
                    'reporter_id' => $actor->id,
                    'reason' => $reason,
                    'detail' => $detail !== null ? mb_substr(trim($detail), 0, 1000) : null,
                    'status' => ReportStatus::Open->value,
                ]);

                AuditEvent::query()->create([
                    'actor_id' => $actor->id,
                    'subject_type' => 'chat_message_report',
                    'subject_id' => (string) $report->id,
                    'action' => 'chat.message_reported',
                    'purpose' => 'Chat message reported for moderation review',
                    'metadata' => [
                        'conversation_id' => (int) $message->conversation_id,
                        'message_id' => (int) $message->id,
                        'reason' => $reason,
                    ],
                ]);

                $this->outbox->record(
                    'chat.message_reported',
                    'chat_message_report',
                    (string) $report->id,
                    [
                        'report_id' => (int) $report->id,
                        'conversation_id' => (int) $message->conversation_id,
                        'message_id' => (int) $message->id,
                        'reason' => $reason,
                    ],
                    ['idempotency_key' => "chat-report-{$message->id}-{$actor->id}"],
                );

                return $report;
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyError($e)) {
                throw ApiException::conflict(__('chat.report_already_submitted'));
            }
            throw $e;
        }

        return [
            'report_id' => (int) $report->id,
            'status' => $report->status,
        ];
    }

    /** @return array{0: Conversation, 1: ConversationParticipant} */
    private function loadAuthorizedMember(User $actor, int $conversationId): array
    {
        $conversation = Conversation::query()->whereKey($conversationId)->first();
        if ($conversation === null) {
            throw ApiException::notFound(__('chat.conversation_not_found'));
        }

        $participant = ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $actor->id)
            ->first();

        if ($participant === null) {
            throw ApiException::forbidden(__('chat.access_denied'));
        }

        return [$conversation, $participant];
    }

    private function guardEnabledAndAdult(User $actor): void
    {
        try {
            ChatPolicy::assertEnabled((bool) config('chat.enabled', false));
            ChatPolicy::assertAdultRole((string) $actor->role, (bool) config('chat.minors_enabled', false));
        } catch (DomainException $e) {
            throw $this->mapDomainError($e);
        }
    }

    private function mapDomainError(DomainException $e): ApiException
    {
        return match ($e->getMessage()) {
            'chat_disabled' => ApiException::forbidden(__('chat.disabled')),
            'chat_minors_disabled' => ApiException::forbidden(__('chat.minors_disabled')),
            'chat_access_denied' => ApiException::forbidden(__('chat.access_denied')),
            'chat_assignment_inactive' => ApiException::conflict(__('chat.assignment_inactive')),
            'chat_conversation_read_only' => ApiException::conflict(__('chat.conversation_read_only')),
            'chat_message_type_forbidden' => ApiException::validation(['type' => [__('chat.message_type_forbidden')]]),
            default => ApiException::forbidden(),
        };
    }

    /**
     * @param  array<string, mixed>|null  $booking
     * @return array<string, mixed>
     */
    private function presentConversation(Conversation $conversation, ConversationParticipant $participant, User $actor, ?array $booking): array
    {
        $counterpartId = (int) $actor->id === (int) $conversation->learner_id
            ? (int) $conversation->teacher_id
            : (int) $conversation->learner_id;
        $counterpart = User::query()->select(['id', 'name', 'role'])->find($counterpartId);

        $lastMessage = ChatMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('seq', '>', (int) $participant->hidden_before_seq)
            ->orderByDesc('seq')
            ->first();

        $canSend = (ConversationStatus::tryFrom((string) $conversation->status) ?? ConversationStatus::Archived)->allowsSending();
        $unread = max(0, (int) $conversation->last_seq - (int) $participant->last_read_seq);

        return [
            'id' => (int) $conversation->id,
            'assignment_id' => (int) $conversation->assignment_id,
            'status' => $conversation->status,
            'last_seq' => (int) $conversation->last_seq,
            'unread_count' => $unread,
            'pinned' => $participant->pinned_at !== null,
            'muted_until' => $participant->muted_until?->toIso8601String(),
            'last_read_seq' => (int) $participant->last_read_seq,
            'counterpart' => [
                'id' => $counterpart !== null ? (int) $counterpart->id : $counterpartId,
                'display_name' => $counterpart !== null ? (string) $counterpart->name : '',
                'role' => $counterpart !== null ? (string) $counterpart->role : 'learner',
            ],
            'last_message' => $lastMessage !== null ? $this->presentMessage($lastMessage) : null,
            'capabilities' => [
                'can_send' => $canSend,
                'can_report' => true,
                'can_edit' => $canSend,
                'can_delete' => $canSend,
                'can_send_media' => false,
                'can_send_audio' => false,
                'is_minor_supervised' => false,
            ],
            'next_lesson' => $booking !== null ? [
                'booking_id' => (int) $booking['id'],
                'starts_at' => (string) $booking['starts_at'],
                'ends_at' => (string) $booking['ends_at'],
                'status' => (string) $booking['status'],
            ] : null,
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentMessage(ChatMessage $message): array
    {
        return [
            'id' => (int) $message->id,
            'conversation_id' => (int) $message->conversation_id,
            'sender_id' => $message->sender_id !== null ? (int) $message->sender_id : null,
            'client_id' => $message->client_id,
            'seq' => (int) $message->seq,
            'type' => $message->type,
            'body' => $message->deleted_at !== null ? null : $message->body,
            'payload' => $message->deleted_at !== null ? (object) [] : (is_array($message->payload) ? $message->payload : (object) []),
            'reply_to_id' => $message->reply_to_id !== null ? (int) $message->reply_to_id : null,
            'edited_at' => $message->edited_at?->toIso8601String(),
            'deleted_at' => $message->deleted_at?->toIso8601String(),
            'sent_at' => $message->created_at?->toIso8601String(),
            'version' => (int) $message->version,
        ];
    }

    private function isDuplicateKeyError(QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $driverCode === 1062 || str_contains(strtolower($e->getMessage()), 'unique constraint failed');
    }
}
