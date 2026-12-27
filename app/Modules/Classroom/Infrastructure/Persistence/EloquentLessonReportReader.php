<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Persistence;

use App\Modules\Classroom\Application\DTOs\LessonReportRead;
use App\Modules\Classroom\Application\Ports\LessonReportReader;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;

final class EloquentLessonReportReader implements LessonReportReader
{
    public function approvedForLearner(int $accountId, string $lessonId): ?LessonReportRead
    {
        if ($accountId < 1 || ! ctype_digit($lessonId)) {
            return null;
        }

        $report = LessonReport::query()
            ->where('booking_id', (int) $lessonId)
            ->where('learner_id', $accountId)
            ->where('status', 'published')
            ->first();

        if ($report === null) {
            return null;
        }

        // Map persisted 'published' status to the merged port's canonical 'approved' state.
        return new LessonReportRead(
            id: (string) $report->id,
            lessonId: (string) $report->booking_id,
            learnerAccountId: (int) $report->learner_id,
            state: 'approved',
            teacherNote: $report->summary,
        );
    }
}
