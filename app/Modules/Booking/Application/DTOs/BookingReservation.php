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
        if ($learnerAccountId < 1 || $teacherId === '' || $programId === '' || $subscriptionId === ''
            || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('invalid_booking_reservation');
        }
    }
}
