<?php

declare(strict_types=1);

namespace App\Modules\Booking\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * Pure-PHP DST-safe timestamp parser for UTC instants and IANA local wall-clock inputs.
 * Rejects spring-forward DST gaps instead of silently shifting and requires explicit
 * resolution for fall-back ambiguous local times (FR-BOOK-007, J04).
 */
final class DstSafeTimeParser
{
    private const EXPLICIT_OFFSET_RE = '/(?:Z|[+-]\d{2}:\d{2}|[+-]\d{4})$/i';

    private const WALL_CLOCK_RE = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?(?:\.\d+)?$/';

    /**
     * @param  string|null  $dstResolution  "earlier", "later", or an explicit UTC offset like "+02:00"
     * @param  list<string>|null  $offeredOffsets  Populated with candidate UTC offsets when ambiguous
     */
    public static function parseToUtc(
        string $value,
        ?string $timezone = null,
        ?string $dstResolution = null,
        ?array &$offeredOffsets = null,
    ): DateTimeImmutable {
        $offeredOffsets = null;
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException('invalid_datetime');
        }

        $utc = new DateTimeZone('UTC');

        // Explicit offset or UTC 'Z' identifies an unambiguous instant directly.
        if (preg_match(self::EXPLICIT_OFFSET_RE, $trimmed) === 1) {
            if ($timezone !== null) {
                self::assertValidTimezone($timezone);
            }

            try {
                return (new DateTimeImmutable($trimmed))->setTimezone($utc);
            } catch (Exception $e) {
                throw new InvalidArgumentException('invalid_datetime', 0, $e);
            }
        }

        // Offset-less wall-clock value requires an IANA timezone for DST safety.
        $tzId = $timezone ?? 'UTC';
        $tz = self::assertValidTimezone($tzId);

        if (preg_match(self::WALL_CLOCK_RE, $trimmed, $m) !== 1) {
            try {
                return (new DateTimeImmutable($trimmed, $tz))->setTimezone($utc);
            } catch (Exception $e) {
                throw new InvalidArgumentException('invalid_datetime', 0, $e);
            }
        }

        $seconds = $m[3] ?? '00';
        $canonicalLocal = "{$m[1]} {$m[2]}:{$seconds}";

        // Validate calendar date (e.g. reject 2027-02-30).
        [$year, $month, $day] = array_map('intval', explode('-', $m[1]));
        [$hour, $minute, $second] = array_map('intval', explode(':', "{$m[2]}:{$seconds}"));
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidArgumentException('invalid_datetime');
        }

        // Probe transitions within +/- 18 hours around a UTC anchor for this wall clock.
        $anchor = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $canonicalLocal, $utc);
        if ($anchor === false) {
            throw new InvalidArgumentException('invalid_datetime');
        }

        $windowStart = $anchor->getTimestamp() - 64800;
        $windowEnd = $anchor->getTimestamp() + 64800;
        $transitions = $tz->getTransitions($windowStart, $windowEnd);

        /** @var list<array{instant: DateTimeImmutable, offset: string}> $matches */
        $matches = [];
        $seenOffsets = [];

        if (is_array($transitions) && $transitions !== []) {
            foreach ($transitions as $tr) {
                $offsetSeconds = (int) $tr['offset'];
                $offsetStr = self::formatOffset($offsetSeconds);
                if (isset($seenOffsets[$offsetStr])) {
                    continue;
                }
                $seenOffsets[$offsetStr] = true;

                $candidateUtc = $anchor->setTimestamp($anchor->getTimestamp() - $offsetSeconds);
                $roundTrip = $candidateUtc->setTimezone($tz);
                if ($roundTrip->format('Y-m-d H:i:s') === $canonicalLocal
                    && $roundTrip->getOffset() === $offsetSeconds) {
                    $matches[] = ['instant' => $candidateUtc, 'offset' => $offsetStr];
                }
            }
        } else {
            $probe = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $canonicalLocal, $tz);
            if ($probe !== false && $probe->format('Y-m-d H:i:s') === $canonicalLocal) {
                $matches[] = ['instant' => $probe->setTimezone($utc), 'offset' => self::formatOffset($probe->getOffset())];
            }
        }

        if ($matches === []) {
            throw new InvalidArgumentException('dst_gap');
        }

        // Sort chronologically (earlier instant first).
        usort($matches, static fn (array $a, array $b): int => $a['instant'] <=> $b['instant']);

        if (count($matches) === 1) {
            return $matches[0]['instant'];
        }

        $offeredOffsets = array_column($matches, 'offset');

        if ($dstResolution === null || trim($dstResolution) === '') {
            throw new InvalidArgumentException('dst_ambiguous_needs_resolution');
        }

        $res = strtolower(trim($dstResolution));
        if ($res === 'earlier') {
            return $matches[0]['instant'];
        }
        if ($res === 'later') {
            return $matches[count($matches) - 1]['instant'];
        }

        foreach ($matches as $match) {
            if (strtolower($match['offset']) === $res) {
                return $match['instant'];
            }
        }

        throw new InvalidArgumentException('dst_resolution_invalid');
    }

    public static function assertValidTimezone(string $timezone): DateTimeZone
    {
        if (trim($timezone) === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('booking_invalid_timezone');
        }

        return new DateTimeZone($timezone);
    }

    private static function formatOffset(int $offsetSeconds): string
    {
        $sign = $offsetSeconds >= 0 ? '+' : '-';
        $abs = abs($offsetSeconds);
        $hours = intdiv($abs, 3600);
        $minutes = intdiv($abs % 3600, 60);

        return sprintf('%s%02d:%02d', $sign, $hours, $minutes);
    }
}
