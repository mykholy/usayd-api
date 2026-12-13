<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\Queries;

use App\Modules\Classroom\Application\DTOs\LessonReportRead;
use App\Modules\Classroom\Application\Ports\LessonReportReader;
use DomainException;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class GetOwnPublishedReport
{
    public function __construct(private LessonReportReader $reader) {}

    public function execute(int $accountId, string $role, string $lessonId): ?LessonReportRead
    {
        if ($accountId < 1 || $role !== 'learner') {
            throw new DomainException('report_scope_denied');
        }

        if (trim($lessonId) === '') {
            throw new InvalidArgumentException('invalid_lesson_id');
        }

        $row = $this->reader->approvedForLearner($accountId, $lessonId);

        if ($row !== null && ($row->learnerAccountId !== $accountId || $row->lessonId !== $lessonId || $row->state !== 'approved')) {
            throw new UnexpectedValueException('report_reader_scope_violation');
        }

        return $row;
    }
}
