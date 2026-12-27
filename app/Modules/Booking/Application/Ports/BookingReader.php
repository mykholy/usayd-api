<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Ports;

use App\Modules\Booking\Application\DTOs\BookingRead;
use DateTimeImmutable;

interface BookingReader
{
    /** @return list<BookingRead> */
    public function forLearner(int $accountId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array;

    /** @return list<BookingRead> */
    public function forTeacher(int $accountId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array;
}
