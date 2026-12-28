<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Domain\BookingStatus;
use PHPUnit\Framework\TestCase;

final class BookingStatusTest extends TestCase
{
    public function test_allowed_state_transitions(): void
    {
        $this->assertTrue(BookingStatus::Pending->allowsTransitionTo(BookingStatus::Confirmed));
        $this->assertTrue(BookingStatus::Pending->allowsTransitionTo(BookingStatus::Completed));
        $this->assertTrue(BookingStatus::Pending->allowsTransitionTo(BookingStatus::Cancelled));
        $this->assertTrue(BookingStatus::Confirmed->allowsTransitionTo(BookingStatus::Completed));
        $this->assertTrue(BookingStatus::Confirmed->allowsTransitionTo(BookingStatus::Cancelled));

        $this->assertFalse(BookingStatus::Confirmed->allowsTransitionTo(BookingStatus::Pending));
        $this->assertFalse(BookingStatus::Completed->allowsTransitionTo(BookingStatus::Cancelled));
        $this->assertFalse(BookingStatus::Completed->allowsTransitionTo(BookingStatus::Confirmed));
        $this->assertFalse(BookingStatus::Cancelled->allowsTransitionTo(BookingStatus::Confirmed));
        $this->assertFalse(BookingStatus::Cancelled->allowsTransitionTo(BookingStatus::Completed));
    }

    public function test_active_cancel_reschedule_helpers(): void
    {
        $this->assertTrue(BookingStatus::Pending->isActive());
        $this->assertTrue(BookingStatus::Confirmed->isActive());
        $this->assertTrue(BookingStatus::Completed->isActive());
        $this->assertFalse(BookingStatus::Cancelled->isActive());

        $this->assertTrue(BookingStatus::Pending->canBeCancelled());
        $this->assertTrue(BookingStatus::Confirmed->canBeCancelled());
        $this->assertFalse(BookingStatus::Completed->canBeCancelled());
        $this->assertFalse(BookingStatus::Cancelled->canBeCancelled());

        $this->assertTrue(BookingStatus::Pending->canBeRescheduled());
        $this->assertTrue(BookingStatus::Confirmed->canBeRescheduled());
        $this->assertFalse(BookingStatus::Completed->canBeRescheduled());
        $this->assertFalse(BookingStatus::Cancelled->canBeRescheduled());
    }
}
