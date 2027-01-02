<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Services;

use App\Models\User;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Chat\Domain\ChatPolicy;
use App\Modules\Chat\Domain\ChatSocketEventContract;
use App\Modules\Chat\Domain\ConversationStatus;
use App\Modules\Chat\Infrastructure\Models\Conversation;
use App\Modules\Chat\Infrastructure\Models\ConversationParticipant;
use DomainException;

/**
 * Revalidates Sanctum actor authorization for Socket.IO /chat connect and every operation.
 * Returns a deterministic revocation signal when feature flags, consent, membership,
 * or backing assignment eligibility changes mid-session.
 */
final readonly class ChatSocketAuthorizer
{
    public function __construct(
        private LessonBookingAccess $bookings,
    ) {}

    /**
     * Authorize an authenticated actor against the /chat namespace and conversation room.
     *
     * @return array{
     *     allowed: bool,
     *     revoke: bool,
     *     reason: string|null,
     *     namespace: string,
     *     room: string|null,
     *     conversation_id: int|null,
     *     last_seq: int|null,
     *     can_send: bool
     * }
     */
    public function authorizeOperation(User $actor, ?int $conversationId = null): array
    {
        try {
            ChatPolicy::assertEnabled((bool) config('chat.enabled', false));
            ChatPolicy::assertAdultRole((string) $actor->role, (bool) config('chat.minors_enabled', false));
        } catch (DomainException $e) {
            return $this->deny($e->getMessage(), revoke: true);
        }

        if ((string) ($actor->status ?? 'active') !== 'active') {
            return $this->deny('chat_actor_inactive', revoke: true);
        }

        if ($conversationId === null) {
            return [
                'allowed' => true,
                'revoke' => false,
                'reason' => null,
                'namespace' => ChatSocketEventContract::NAMESPACE,
                'room' => null,
                'conversation_id' => null,
                'last_seq' => null,
                'can_send' => false,
            ];
        }

        $conversation = Conversation::query()->whereKey($conversationId)->first();
        if ($conversation === null) {
            return $this->deny('chat_conversation_not_found', revoke: true);
        }

        $participant = ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $actor->id)
            ->first();
        if ($participant === null) {
            return $this->deny('chat_access_denied', revoke: true);
        }

        $booking = $this->bookings->findBooking((int) $conversation->assignment_id);
        if ($booking === null) {
            return $this->deny('chat_assignment_revoked', revoke: true);
        }

        try {
            ChatPolicy::assertAssignmentParticipant(
                (int) $actor->id,
                (int) $booking['learner_id'],
                (int) $booking['teacher_id'],
            );
            ChatPolicy::assertAssignmentActive((string) $booking['status']);
        } catch (DomainException $e) {
            return $this->deny($e->getMessage(), revoke: true);
        }

        $counterpartId = (int) $actor->id === (int) $conversation->learner_id
            ? (int) $conversation->teacher_id
            : (int) $conversation->learner_id;
        $counterpart = User::query()->select(['id', 'role'])->find($counterpartId);
        if ($counterpart !== null) {
            try {
                ChatPolicy::assertAdultRole((string) $counterpart->role, (bool) config('chat.minors_enabled', false));
            } catch (DomainException $e) {
                return $this->deny($e->getMessage(), revoke: true);
            }
        }

        $status = ConversationStatus::tryFrom((string) $conversation->status) ?? ConversationStatus::Archived;

        return [
            'allowed' => true,
            'revoke' => false,
            'reason' => null,
            'namespace' => ChatSocketEventContract::NAMESPACE,
            'room' => "conversation:{$conversation->id}",
            'conversation_id' => (int) $conversation->id,
            'last_seq' => (int) $conversation->last_seq,
            'can_send' => $status->allowsSending(),
        ];
    }

    /**
     * @return array{
     *     allowed: bool,
     *     revoke: bool,
     *     reason: string,
     *     namespace: string,
     *     room: null,
     *     conversation_id: null,
     *     last_seq: null,
     *     can_send: false
     * }
     */
    private function deny(string $reason, bool $revoke): array
    {
        return [
            'allowed' => false,
            'revoke' => $revoke,
            'reason' => $reason,
            'namespace' => ChatSocketEventContract::NAMESPACE,
            'room' => null,
            'conversation_id' => null,
            'last_seq' => null,
            'can_send' => false,
        ];
    }
}
