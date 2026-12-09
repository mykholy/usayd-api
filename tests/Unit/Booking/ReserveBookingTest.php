<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Application\Actions\ReserveBooking;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

class ReserveBookingTest extends TestCase
{
    private function request(): BookingReservation
    {
        return new BookingReservation(
            7,
            'teacher-1',
            'program-1',
            'subscription-1',
            new SlotInterval(new DateTimeImmutable('2026-12-10T16:00:00Z'), new DateTimeImmutable('2026-12-10T16:30:00Z')),
            'fixture-reservation-key',
        );
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10T15:00:00Z');
    }

    public function test_reservation_steps_run_in_transaction_order(): void
    {
        $request = $this->request();
        $store = $this->createMock(BookingReservationTransaction::class);
        $steps = [];
        $store->expects($this->once())->method('run')->with($request, $this->callback(is_callable(...)))->willReturnCallback(
            function (BookingReservation $input, callable $operation) use (&$steps): string {
                $steps[] = 'lock';

                return $operation();
            }
        );
        $store->expects($this->once())->method('slotAvailable')->with($request)->willReturnCallback(function () use (&$steps): bool {
            $steps[] = 'slot';

            return true;
        });
        $store->expects($this->once())->method('reserveCredit')->with($request)->willReturnCallback(function () use (&$steps): bool {
            $steps[] = 'credit';

            return true;
        });
        $store->expects($this->once())->method('create')->with($request)->willReturnCallback(function () use (&$steps): string {
            $steps[] = 'create';

            return 'booking-1';
        });

        $this->assertSame('booking-1', (new ReserveBooking($store))->execute(7, 'learner', $request, $this->now()));
        $this->assertSame(['lock', 'slot', 'credit', 'create'], $steps);
    }

    public function test_other_learner_cannot_enter_transaction(): void
    {
        $store = $this->createMock(BookingReservationTransaction::class);
        $store->expects($this->never())->method('run');
        $this->expectException(DomainException::class);

        (new ReserveBooking($store))->execute(8, 'learner', $this->request(), $this->now());
    }

    public function test_unavailable_slot_cannot_reserve_credit(): void
    {
        $store = $this->createMock(BookingReservationTransaction::class);
        $store->method('run')->willReturnCallback(fn (BookingReservation $input, callable $operation): string => $operation());
        $store->method('slotAvailable')->willReturn(false);
        $store->expects($this->never())->method('reserveCredit');
        $store->expects($this->never())->method('create');
        $this->expectException(DomainException::class);

        (new ReserveBooking($store))->execute(7, 'learner', $this->request(), $this->now());
    }

    public function test_insufficient_entitlement_cannot_create_booking(): void
    {
        $store = $this->createMock(BookingReservationTransaction::class);
        $store->method('run')->willReturnCallback(fn (BookingReservation $input, callable $operation): string => $operation());
        $store->method('slotAvailable')->willReturn(true);
        $store->method('reserveCredit')->willReturn(false);
        $store->expects($this->never())->method('create');
        $this->expectException(DomainException::class);

        (new ReserveBooking($store))->execute(7, 'learner', $this->request(), $this->now());
    }

    public function test_replayed_result_does_not_reserve_credit_again(): void
    {
        $store = $this->createMock(BookingReservationTransaction::class);
        $store->method('run')->willReturn('existing-booking');
        $store->expects($this->never())->method('reserveCredit');
        $store->expects($this->never())->method('create');

        $this->assertSame('existing-booking', (new ReserveBooking($store))->execute(7, 'learner', $this->request(), $this->now()));
    }
}
