<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Application\DTOs\AvailableSlot;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Queries\FindAvailableSlots;
use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class FindAvailableSlotsTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-14T15:00:00Z');
    }

    private function range(): SlotInterval
    {
        return new SlotInterval($this->now()->modify('+1 hour'), $this->now()->modify('+2 hours'));
    }

    private function slot(string $id = 'slot-a', string $teacher = 'teacher-1'): AvailableSlot
    {
        return new AvailableSlot($id, $teacher, 'program-1', $this->range());
    }

    private function query(AvailableSlotReader $reader): FindAvailableSlots
    {
        // Test-only configured bounds, not approved production policy.
        return new FindAvailableSlots($reader, 3600, 20);
    }

    public function test_scoped_read_accepts_exact_range_boundary(): void
    {
        $row = $this->slot();
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->once())->method('forLearner')->with(7, 'program-1', 'teacher-1', $this->range(), 20)->willReturn([$row]);

        $this->assertSame([$row], $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now()));
    }

    public function test_non_learner_never_reaches_reader(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->never())->method('forLearner');
        $this->expectException(DomainException::class);

        $this->query($reader)->execute(7, 'teacher', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_oversized_range_is_rejected_before_read(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->never())->method('forLearner');
        $this->expectException(InvalidArgumentException::class);
        $range = new SlotInterval($this->range()->startsAt, $this->range()->endsAt->modify('+1 second'));

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $range, 20, $this->now());
    }

    public function test_wrong_teacher_projection_is_rejected(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([$this->slot('slot-a', 'other-teacher')]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_scope_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_duplicate_slots_are_rejected(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([$this->slot(), $this->slot()]);
        $this->expectException(UnexpectedValueException::class);

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_unstable_tie_order_is_rejected(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([$this->slot('slot-b'), $this->slot('slot-a')]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_order_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_empty_availability_is_a_valid_result(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->once())->method('forLearner')->willReturn([]);

        $this->assertSame([], $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now()));
    }

    public function test_past_range_never_reaches_reader(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->never())->method('forLearner');
        $this->expectException(InvalidArgumentException::class);
        $range = new SlotInterval($this->now()->modify('-1 second'), $this->now()->modify('+1 second'));

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $range, 20, $this->now());
    }

    public function test_wrong_program_projection_is_rejected(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([new AvailableSlot('slot-a', 'teacher-1', 'other-program', $this->range())]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_scope_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_reader_cannot_exceed_requested_page_size(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([$this->slot('slot-a'), $this->slot('slot-b')]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_page_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 1, $this->now());
    }

    public function test_non_list_reader_projection_is_rejected(): void
    {
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn(['slot-a' => $this->slot()]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_page_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $this->range(), 20, $this->now());
    }

    public function test_slot_starting_now_is_not_advertised_as_bookable(): void
    {
        $range = new SlotInterval($this->now(), $this->now()->modify('+1 hour'));
        $row = new AvailableSlot('slot-now', 'teacher-1', 'program-1', $range);
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->method('forLearner')->willReturn([$row]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('availability_reader_scope_violation');

        $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $range, 20, $this->now());
    }

    public function test_range_starting_now_accepts_future_slots(): void
    {
        $range = new SlotInterval($this->now(), $this->now()->modify('+1 hour'));
        $row = new AvailableSlot('slot-future', 'teacher-1', 'program-1', new SlotInterval($this->now()->modify('+1 second'), $range->endsAt));
        $reader = $this->createMock(AvailableSlotReader::class);
        $reader->expects($this->once())->method('forLearner')->willReturn([$row]);

        $this->assertSame([$row], $this->query($reader)->execute(7, 'learner', 'program-1', 'teacher-1', $range, 20, $this->now()));
    }
}
