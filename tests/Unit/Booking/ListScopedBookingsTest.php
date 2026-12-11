<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Application\DTOs\BookingRead;
use App\Modules\Booking\Application\Ports\BookingReader;
use App\Modules\Booking\Application\Queries\ListScopedBookings;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ListScopedBookingsTest extends TestCase
{
    private function from(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10T16:00:00Z');
    }

    private function to(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10T17:00:00Z');
    }

    public function test_teacher_query_uses_assigned_teacher_scope(): void
    {
        $row = new BookingRead('booking-1', 8, 7, $this->from(), $this->to(), 'confirmed');
        $reader = $this->createMock(BookingReader::class);
        $reader->expects($this->never())->method('forLearner');
        $reader->expects($this->once())->method('forTeacher')->with(7, $this->from(), $this->to(), 20)->willReturn([$row]);

        $this->assertSame([$row], (new ListScopedBookings($reader))->execute(7, 'teacher', $this->from(), $this->to(), 20));
    }

    public function test_other_learner_record_is_rejected(): void
    {
        $reader = $this->createMock(BookingReader::class);
        $reader->method('forLearner')->willReturn([new BookingRead('booking-1', 8, 7, $this->from(), $this->to(), 'confirmed')]);
        $this->expectException(UnexpectedValueException::class);

        (new ListScopedBookings($reader))->execute(7, 'learner', $this->from(), $this->to(), 20);
    }

    public function test_booking_at_exclusive_end_is_rejected(): void
    {
        $reader = $this->createMock(BookingReader::class);
        $reader->method('forLearner')->willReturn([new BookingRead('booking-1', 7, 8, $this->to(), $this->to()->modify('+30 minutes'), 'confirmed')]);
        $this->expectException(UnexpectedValueException::class);

        (new ListScopedBookings($reader))->execute(7, 'learner', $this->from(), $this->to(), 20);
    }

    public function test_admin_cannot_enter_participant_read_scope(): void
    {
        $reader = $this->createMock(BookingReader::class);
        $reader->expects($this->never())->method('forLearner');
        $reader->expects($this->never())->method('forTeacher');
        $this->expectException(DomainException::class);

        (new ListScopedBookings($reader))->execute(7, 'admin', $this->from(), $this->to(), 20);
    }

    public function test_duplicate_booking_projections_are_rejected(): void
    {
        $row = new BookingRead('booking-1', 7, 8, $this->from(), $this->to(), 'confirmed');
        $reader = $this->createMock(BookingReader::class);
        $reader->method('forLearner')->willReturn([$row, $row]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('booking_reader_duplicate_violation');
        (new ListScopedBookings($reader))->execute(7, 'learner', $this->from(), $this->to(), 20);
    }

    public function test_non_list_reader_result_is_rejected(): void
    {
        $row = new BookingRead('booking-1', 7, 8, $this->from(), $this->to(), 'confirmed');
        $reader = $this->createMock(BookingReader::class);
        $reader->method('forLearner')->willReturn(['booking-1' => $row]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('booking_reader_shape_violation');
        (new ListScopedBookings($reader))->execute(7, 'learner', $this->from(), $this->to(), 20);
    }

    public function test_empty_list_is_valid(): void
    {
        $reader = $this->createMock(BookingReader::class);
        $reader->expects($this->once())->method('forLearner')->willReturn([]);

        $this->assertSame([], (new ListScopedBookings($reader))->execute(7, 'learner', $this->from(), $this->to(), 20));
    }
}
