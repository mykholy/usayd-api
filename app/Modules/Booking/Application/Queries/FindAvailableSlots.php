<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Queries;

use App\Modules\Booking\Application\DTOs\AvailableSlot;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use UnexpectedValueException;

/** Narrow review candidate. No implicit default range, guest access, booking or hold. */
final readonly class FindAvailableSlots
{
    public function __construct(
        private AvailableSlotReader $reader,
        private int $maxRangeSeconds,
        private int $maxPageSize,
    ) {
        if ($maxRangeSeconds < 1 || $maxPageSize < 1) {
            throw new InvalidArgumentException('invalid_availability_limits');
        }
    }

    /** @return list<AvailableSlot> */
    public function execute(int $accountId, string $role, string $programId, string $teacherId, SlotInterval $range, int $limit, DateTimeImmutable $serverNow): array
    {
        if ($accountId < 1 || $role !== 'learner') {
            throw new DomainException('availability_scope_denied');
        }

        if (trim($programId) === '' || trim($teacherId) === '' || $range->startsAt < $serverNow
            || $range->endsAt > $range->startsAt->modify('+'.$this->maxRangeSeconds.' seconds')
            || $limit < 1 || $limit > $this->maxPageSize) {
            throw new InvalidArgumentException('invalid_availability_query');
        }

        $rows = $this->reader->forLearner($accountId, $programId, $teacherId, $range, $limit);

        if (! array_is_list($rows) || count($rows) > $limit) {
            throw new UnexpectedValueException('availability_reader_page_violation');
        }

        $seen = [];
        $previous = null;

        foreach ($rows as $row) {
            if (! $row instanceof AvailableSlot || $row->teacherId !== $teacherId || $row->programId !== $programId
                || $row->interval->startsAt <= $serverNow
                || $row->interval->startsAt < $range->startsAt || $row->interval->endsAt > $range->endsAt
                || isset($seen[$row->id])) {
                throw new UnexpectedValueException('availability_reader_scope_violation');
            }

            if ($previous !== null && ($row->interval->startsAt < $previous->interval->startsAt
                || ($row->interval->startsAt == $previous->interval->startsAt && strcmp($row->id, $previous->id) < 0))) {
                throw new UnexpectedValueException('availability_reader_order_violation');
            }

            $seen[$row->id] = true;
            $previous = $row;
        }

        return $rows;
    }
}
