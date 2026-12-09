<?php

namespace App\Modules\Classroom\Domain;

use InvalidArgumentException;

/**
 * Calculates coverage in whole epoch seconds from already verified, paired events.
 * No attendance verdict, grade, entitlement debit or payout is produced here.
 */
final class AttendanceCoverage
{
    /** @param list<array{start: int, end: int}> $intervals */
    public function seconds(int $lessonStart, int $lessonEnd, array $intervals): int
    {
        if ($lessonStart < 0 || $lessonEnd <= $lessonStart) {
            throw new InvalidArgumentException('invalid_lesson_interval');
        }

        $clipped = [];

        foreach ($intervals as $interval) {
            if ($interval['start'] < 0 || $interval['end'] <= $interval['start']) {
                throw new InvalidArgumentException('invalid_attendance_interval');
            }

            $start = max($lessonStart, $interval['start']);
            $end = min($lessonEnd, $interval['end']);

            if ($start < $end) {
                $clipped[] = [$start, $end];
            }
        }

        usort($clipped, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $total = 0;
        $coveredUntil = $lessonStart;

        foreach ($clipped as [$start, $end]) {
            $total += max(0, $end - max($start, $coveredUntil));
            $coveredUntil = max($coveredUntil, $end);
        }

        return $total;
    }
}
