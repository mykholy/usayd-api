<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\Ports;

use App\Modules\Classroom\Application\DTOs\LessonReportRead;

interface LessonReportReader
{
    /** Find only the approved report for this learner and lesson. */
    public function approvedForLearner(int $accountId, string $lessonId): ?LessonReportRead;
}
