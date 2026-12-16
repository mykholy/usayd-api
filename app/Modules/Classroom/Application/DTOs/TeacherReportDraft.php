<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\DTOs;

use InvalidArgumentException;

final readonly class TeacherReportDraft
{
    /**
     * Candidate internal write model, not the approved HTTP schema.
     *
     * @param  array<string, string>  $ratings  Passage reference to rubric choice
     * @param  list<string>  $homework
     */
    public function __construct(
        public string $lessonId,
        public string $attendanceOutcome,
        public array $ratings,
        public string $note,
        public array $homework,
        public int $expectedRevision,
    ) {
        if ($lessonId === '' || $expectedRevision < 0 || trim($attendanceOutcome) === ''
            || trim($note) === '' || $ratings === [] || $homework === [] || ! array_is_list($homework)) {
            throw new InvalidArgumentException('incomplete_report_draft');
        }

        foreach ($ratings as $passage => $rating) {
            if (! is_string($passage) || trim($passage) === '' || ! is_string($rating) || trim($rating) === '') {
                throw new InvalidArgumentException('invalid_report_rating');
            }
        }

        foreach ($homework as $task) {
            if (! is_string($task) || trim($task) === '') {
                throw new InvalidArgumentException('invalid_report_homework');
            }
        }
    }
}
