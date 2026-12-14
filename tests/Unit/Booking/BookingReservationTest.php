<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class BookingReservationTest extends TestCase
{
    private function reservation(
        int $learner = 7,
        string $teacher = 'teacher-1',
        string $program = 'program-1',
        string $subscription = 'subscription-1',
        string $start = '2026-12-20T16:00:00.123456Z',
        string $end = '2026-12-20T16:30:00.123456Z',
        string $key = 'test-key',
    ): BookingReservation {
        return new BookingReservation($learner, $teacher, $program, $subscription, new SlotInterval(new DateTimeImmutable($start), new DateTimeImmutable($end)), $key);
    }

    public function test_equivalent_instants_and_different_retry_key_have_same_fingerprint(): void
    {
        $first = $this->reservation()->fingerprint();
        $second = $this->reservation(start: '2026-12-20T18:00:00.123456+02:00', end: '2026-12-20T18:30:00.123456+02:00', key: 'other-key')->fingerprint();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        $this->assertSame($first, $second);
    }

    public function test_every_resolved_business_field_changes_fingerprint(): void
    {
        $first = $this->reservation()->fingerprint();
        $changed = [
            $this->reservation(learner: 8),
            $this->reservation(teacher: 'teacher-2'),
            $this->reservation(program: 'program-2'),
            $this->reservation(subscription: 'subscription-2'),
            $this->reservation(start: '2026-12-20T16:00:00.123457Z'),
            $this->reservation(end: '2026-12-20T16:30:00.123457Z'),
        ];

        foreach ($changed as $reservation) {
            $this->assertNotSame($first, $reservation->fingerprint());
        }
    }

    public function test_structured_encoding_prevents_identifier_boundary_collisions(): void
    {
        $this->assertNotSame(
            $this->reservation(teacher: 'a:b', program: 'c')->fingerprint(),
            $this->reservation(teacher: 'a', program: 'b:c')->fingerprint(),
        );
    }
}
