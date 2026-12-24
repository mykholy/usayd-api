<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Queries;

use App\Modules\Booking\Application\DTOs\BookingRead;
use App\Modules\Booking\Application\Ports\BookingReader;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class ListScopedBookings
{
    public function __construct(private BookingReader $reader) {}

    /** @return list<BookingRead> */
    public function execute(int $accountId, string $role, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        if ($accountId < 1 || ! in_array($role, ['learner', 'teacher'], true)) {
            throw new DomainException('booking_scope_denied');
        }

        if ($from >= $to || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('invalid_booking_range');
        }

        $rows = $role === 'learner'
            ? $this->reader->forLearner($accountId, $from, $to, $limit)
            : $this->reader->forTeacher($accountId, $from, $to, $limit);

        if (! array_is_list($rows)) {
            throw new UnexpectedValueException('booking_reader_shape_violation');
        }

        if (count($rows) > $limit) {
            throw new UnexpectedValueException('booking_reader_limit_violation');
        }

        $seen = [];
        foreach ($rows as $row) {
            if (! $row instanceof BookingRead
                || ($role === 'learner' ? $row->learnerAccountId : $row->teacherAccountId) !== $accountId
                || $row->startsAt >= $to || $row->endsAt <= $from) {
                throw new UnexpectedValueException('booking_reader_scope_violation');
            }

            if (isset($seen[$row->id])) {
                throw new UnexpectedValueException('booking_reader_duplicate_violation');
            }

            $seen[$row->id] = true;
        }

        return $rows;
    }
}
