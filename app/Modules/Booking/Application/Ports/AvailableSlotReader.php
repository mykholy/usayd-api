<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Ports;

use App\Modules\Booking\Application\DTOs\AvailableSlot;
use App\Modules\Booking\Domain\SlotInterval;

interface AvailableSlotReader
{
    /**
     * Read-only; implementation must enforce learner eligibility, market, verified
     * teacher/program scope, availability rules, active holds and existing bookings.
     * Return a bounded page ordered by UTC start and opaque slot ID.
     *
     * @return list<AvailableSlot>
     */
    public function forLearner(int $accountId, string $programId, string $teacherId, SlotInterval $range, int $limit): array;
}
