<?php

namespace App\Modules\Classroom\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/** Timing only; an open window never grants permission to join. */
final readonly class JoinWindow
{
    public function __construct(
        private DateTimeImmutable $opensAt,
        private DateTimeImmutable $closesAt,
    ) {
        if ($closesAt <= $opensAt) {
            throw new InvalidArgumentException('invalid_join_window');
        }
    }

    public function contains(DateTimeImmutable $serverNow): bool
    {
        return $serverNow >= $this->opensAt && $serverNow < $this->closesAt;
    }
}
