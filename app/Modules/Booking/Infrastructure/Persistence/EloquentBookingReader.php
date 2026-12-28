<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Persistence;

use App\Modules\Booking\Application\DTOs\BookingRead;
use App\Modules\Booking\Application\Ports\BookingReader;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Booking\Domain\BookingStatus;
use App\Modules\Booking\Infrastructure\Models\Booking;
use DateTimeImmutable;
use DateTimeZone;

final class EloquentBookingReader implements BookingReader, LessonBookingAccess
{
    public function forLearner(int $accountId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        return $this->queryByColumn('learner_id', $accountId, $from, $to, $limit);
    }

    public function forTeacher(int $accountId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        return $this->queryByColumn('teacher_id', $accountId, $from, $to, $limit);
    }

    public function findBooking(int $bookingId, bool $lockForUpdate = false): ?array
    {
        $query = Booking::query()->whereKey($bookingId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $booking = $query->first();
        if ($booking === null) {
            return null;
        }

        $utc = new DateTimeZone('UTC');

        return [
            'id' => (int) $booking->id,
            'learner_id' => (int) $booking->learner_id,
            'teacher_id' => (int) $booking->teacher_id,
            'starts_at' => DateTimeImmutable::createFromInterface($booking->starts_at)->setTimezone($utc)->format(DATE_ATOM),
            'ends_at' => DateTimeImmutable::createFromInterface($booking->ends_at)->setTimezone($utc)->format(DATE_ATOM),
            'status' => $booking->status,
            'meeting_url' => $booking->meeting_url,
        ];
    }

    public function markCompleted(int $bookingId): void
    {
        Booking::query()
            ->whereKey($bookingId)
            ->whereIn('status', BookingStatus::completableValues())
            ->update(['status' => BookingStatus::Completed->value]);
    }

    /** @return list<BookingRead> */
    private function queryByColumn(string $column, int $accountId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        $utc = new DateTimeZone('UTC');

        return Booking::query()
            ->where($column, $accountId)
            ->where('starts_at', '<', $to->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $from->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Booking $b): BookingRead => new BookingRead(
                id: (string) $b->id,
                learnerAccountId: (int) $b->learner_id,
                teacherAccountId: (int) $b->teacher_id,
                startsAt: DateTimeImmutable::createFromInterface($b->starts_at)->setTimezone($utc),
                endsAt: DateTimeImmutable::createFromInterface($b->ends_at)->setTimezone($utc),
                status: $b->status,
            ))
            ->values()->all();
    }
}
