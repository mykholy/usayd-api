<?php

declare(strict_types=1);

namespace Tests\Unit\Booking;

use App\Modules\Booking\Domain\DstSafeTimeParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DstSafeTimeParserTest extends TestCase
{
    public function test_parses_explicit_offset_and_z_to_utc(): void
    {
        $utc = DstSafeTimeParser::parseToUtc('2027-03-28T10:30:00+02:00');
        $this->assertSame('2027-03-28T08:30:00+00:00', $utc->format(DATE_ATOM));

        $z = DstSafeTimeParser::parseToUtc('2027-03-28T08:30:00Z', 'Europe/Berlin');
        $this->assertSame('2027-03-28T08:30:00+00:00', $z->format(DATE_ATOM));
    }

    public function test_rejects_spring_forward_dst_gap(): void
    {
        // Europe/Berlin jumps from 01:59:59+01:00 to 03:00:00+02:00 on 2027-03-28.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dst_gap');

        DstSafeTimeParser::parseToUtc('2027-03-28T02:30:00', 'Europe/Berlin');
    }

    public function test_ambiguous_fall_back_requires_resolution_and_offers_offsets(): void
    {
        $offered = null;
        try {
            DstSafeTimeParser::parseToUtc('2027-10-31T02:30:00', 'Europe/Berlin', null, $offered);
            $this->fail('Expected dst_ambiguous_needs_resolution');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('dst_ambiguous_needs_resolution', $e->getMessage());
            $this->assertSame(['+02:00', '+01:00'], $offered);
        }

        $earlier = DstSafeTimeParser::parseToUtc('2027-10-31T02:30:00', 'Europe/Berlin', 'earlier');
        $later = DstSafeTimeParser::parseToUtc('2027-10-31T02:30:00', 'Europe/Berlin', 'later');
        $byOffset = DstSafeTimeParser::parseToUtc('2027-10-31T02:30:00', 'Europe/Berlin', '+01:00');

        $this->assertSame('2027-10-31T00:30:00+00:00', $earlier->format(DATE_ATOM));
        $this->assertSame('2027-10-31T01:30:00+00:00', $later->format(DATE_ATOM));
        $this->assertSame($later->format(DATE_ATOM), $byOffset->format(DATE_ATOM));
    }

    public function test_rejects_invalid_timezone_and_invalid_calendar_date(): void
    {
        try {
            DstSafeTimeParser::parseToUtc('2027-03-28T10:00:00', 'Mars/Olympus');
            $this->fail('Expected booking_invalid_timezone');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('booking_invalid_timezone', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_datetime');
        DstSafeTimeParser::parseToUtc('2027-02-30T10:00:00', 'UTC');
    }
}
