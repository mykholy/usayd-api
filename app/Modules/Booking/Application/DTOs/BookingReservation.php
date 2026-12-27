<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\DTOs;

use App\Modules\Booking\Domain\SlotInterval;
use InvalidArgumentException;

/** Candidate: selected identifiers and server-resolved slot, never a client-supplied price. */
final readonly class BookingReservation
{
    public function __construct(
        public int $learnerAccountId,
        public string $teacherId,
        public string $programId,
        public string $subscriptionId,
        public SlotInterval $slot,
        public string $idempotencyKey,
    ) {
        if ($learnerAccountId < 1 || trim($teacherId) === '' || trim($programId) === '' || trim($subscriptionId) === ''
            || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('invalid_booking_reservation');
        }
    }

    /**
     * Candidate identity of the server-resolved reservation, excluding the retry key.
     * Not a substitute for an HTTP request fingerprint or durable transaction locking.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'booking-reservation-v1',
            $this->learnerAccountId,
            $this->teacherId,
            $this->programId,
            $this->subscriptionId,
            $this->slot->startsAt->format('Y-m-d\\TH:i:s.u\\Z'),
            $this->slot->endsAt->format('Y-m-d\\TH:i:s.u\\Z'),
        ], JSON_THROW_ON_ERROR));
    }
}
