<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\DTOs;

use InvalidArgumentException;

final readonly class LessonReportRead
{
    public function __construct(
        public string $id,
        public string $lessonId,
        public int $learnerAccountId,
        public string $state,
        public string $teacherNote,
    ) {
        if ($id === '' || $lessonId === '' || $learnerAccountId < 1) {
            throw new InvalidArgumentException('invalid_report_projection');
        }
    }
}
