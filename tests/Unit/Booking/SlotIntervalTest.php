<?php

namespace Tests\Unit\Booking;

use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SlotIntervalTest extends TestCase
{
    private function interval(string $start, string $end): SlotInterval
    {
        return new SlotInterval(new DateTimeImmutable($start), new DateTimeImmutable($end));
    }

    public function test_same_instant_in_different_zones_conflicts(): void
    {
        $first = $this->interval('2026-12-01T19:00:00+03:00', '2026-12-01T19:30:00+03:00');
        $second = $this->interval('2026-12-01T18:00:00+02:00', '2026-12-01T18:30:00+02:00');

        $this->assertTrue($first->overlaps($second));
        $this->assertTrue($second->overlaps($first));
        $this->assertSame('UTC', $first->startsAt->getTimezone()->getName());
    }

    public function test_adjacent_slots_do_not_overlap_but_microsecond_overlap_does(): void
    {
        $slot = $this->interval('2026-12-01T16:00:00Z', '2026-12-01T16:30:00Z');

        $this->assertFalse($slot->overlaps($this->interval('2026-12-01T16:30:00Z', '2026-12-01T17:00:00Z')));
        $this->assertTrue($slot->overlaps($this->interval('2026-12-01T16:29:59.999999Z', '2026-12-01T17:00:00Z')));
    }

    public function test_explicit_dst_fold_instants_remain_distinct(): void
    {
        $first = $this->interval('2026-11-01T01:30:00-04:00', '2026-11-01T01:45:00-04:00');
        $second = $this->interval('2026-11-01T01:30:00-05:00', '2026-11-01T01:45:00-05:00');

        $this->assertFalse($first->overlaps($second));
    }

    public function test_zero_duration_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->interval('2026-12-01T16:00:00Z', '2026-12-01T16:00:00Z');
    }

    public function test_reversed_interval_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->interval('2026-12-01T16:30:00Z', '2026-12-01T16:00:00Z');
    }
}
