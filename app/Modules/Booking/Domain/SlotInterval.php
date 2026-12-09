<?php

namespace App\Modules\Booking\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Immutable half-open interval of actual instants; never parses wall-clock input. */
final readonly class SlotInterval
{
    public DateTimeImmutable $startsAt;

    public DateTimeImmutable $endsAt;

    public function __construct(DateTimeImmutable $startsAt, DateTimeImmutable $endsAt)
    {
        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('slot_end_must_follow_start');
        }

        $utc = new DateTimeZone('UTC');
        $this->startsAt = $startsAt->setTimezone($utc);
        $this->endsAt = $endsAt->setTimezone($utc);
    }

    public function overlaps(self $other): bool
    {
        return $this->startsAt < $other->endsAt && $other->startsAt < $this->endsAt;
    }
}
