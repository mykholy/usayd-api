<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Persistence;

use App\Modules\Booking\Application\DTOs\AvailableSlot;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;
use App\Modules\Booking\Domain\BookingStatus;
use App\Modules\Booking\Domain\SlotInterval;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use DateTimeImmutable;
use DateTimeZone;

final class EloquentAvailableSlotReader implements AvailableSlotReader
{
    public function __construct(private readonly TeacherStatusReader $teachers) {}

    public function forLearner(int $accountId, string $programId, string $teacherId, SlotInterval $range, int $limit): array
    {
        if (! ctype_digit($programId) || ! ctype_digit($teacherId) || $accountId < 1) {
            return [];
        }

        if (! $this->teachers->isActiveTeacher((int) $teacherId)) {
            return [];
        }

        $utc = new DateTimeZone('UTC');
        $now = (new DateTimeImmutable('now', $utc));

        $rows = AvailabilitySlot::query()
            ->where('status', 'open')
            ->where('teacher_id', (int) $teacherId)
            ->where('program_id', (int) $programId)
            ->where('starts_at', '>', $now->format('Y-m-d H:i:s'))
            ->where('starts_at', '>=', $range->startsAt->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->where('ends_at', '<=', $range->endsAt->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('bookings')
                    ->whereColumn('bookings.slot_id', 'availability_slots.id')
                    ->where('bookings.status', '!=', BookingStatus::Cancelled->value);
            })
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $slots = $rows->map(fn (AvailabilitySlot $s): AvailableSlot => new AvailableSlot(
            id: (string) $s->id,
            teacherId: (string) $s->teacher_id,
            programId: (string) $s->program_id,
            interval: new SlotInterval(
                DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc),
                DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc),
            ),
        ))->values()->all();

        usort($slots, fn (AvailableSlot $a, AvailableSlot $b): int => $a->interval->startsAt <=> $b->interval->startsAt ?: strcmp($a->id, $b->id));

        return $slots;
    }
}
