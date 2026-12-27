<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

interface LessonBookingAccess
{
    /**
     * @return array{id: int, learner_id: int, teacher_id: int, starts_at: string, ends_at: string, status: string, meeting_url: string|null}|null
     */
    public function findBooking(int $bookingId, bool $lockForUpdate = false): ?array;

    public function markCompleted(int $bookingId): void;
}
