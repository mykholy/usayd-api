<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\DTOs;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class BookingRead
{
    public function __construct(
        public string $id,
        public int $learnerAccountId,
        public int $teacherAccountId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
    ) {
        if ($id === '' || $learnerAccountId < 1 || $teacherAccountId < 1 || $endsAt <= $startsAt || $status === '') {
            throw new InvalidArgumentException('invalid_booking_projection');
        }
    }
}
