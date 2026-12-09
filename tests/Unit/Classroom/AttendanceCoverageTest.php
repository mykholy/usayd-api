<?php

namespace Tests\Unit\Classroom;

use App\Modules\Classroom\Domain\AttendanceCoverage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AttendanceCoverageTest extends TestCase
{
    public function test_duplicate_overlapping_and_unordered_reconnects_are_counted_once(): void
    {
        $coverage = new AttendanceCoverage;

        $this->assertSame(40, $coverage->seconds(100, 160, [
            ['start' => 130, 'end' => 150],
            ['start' => 100, 'end' => 115],
            ['start' => 110, 'end' => 120],
            ['start' => 130, 'end' => 150],
        ]));
    }

    public function test_coverage_is_clipped_to_lesson_and_empty_events_are_zero(): void
    {
        $coverage = new AttendanceCoverage;

        $this->assertSame(60, $coverage->seconds(100, 160, [
            ['start' => 90, 'end' => 200],
            ['start' => 10, 'end' => 50],
            ['start' => 160, 'end' => 170],
        ]));
        $this->assertSame(0, $coverage->seconds(100, 160, []));
    }

    public function test_gap_is_not_counted(): void
    {
        $this->assertSame(20, (new AttendanceCoverage)->seconds(100, 160, [
            ['start' => 100, 'end' => 110],
            ['start' => 150, 'end' => 160],
        ]));
    }

    public function test_invalid_interval_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AttendanceCoverage)->seconds(100, 160, [
            ['start' => 130, 'end' => 120],
        ]);
    }
}
