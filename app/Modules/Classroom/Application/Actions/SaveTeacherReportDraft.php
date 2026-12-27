<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\Actions;

use App\Modules\Classroom\Application\DTOs\TeacherReportDraft;
use App\Modules\Classroom\Application\Ports\TeacherReportWriter;
use DomainException;
use UnexpectedValueException;

final readonly class SaveTeacherReportDraft
{
    public function __construct(private TeacherReportWriter $writer) {}

    public function execute(int $actorAccountId, string $role, TeacherReportDraft $draft): int
    {
        if ($actorAccountId < 1 || $role !== 'teacher') {
            throw new DomainException('report_write_scope_denied');
        }

        $revision = $this->writer->saveAssignedDraft($actorAccountId, $draft);

        if ($revision <= $draft->expectedRevision) {
            throw new UnexpectedValueException('report_revision_not_advanced');
        }

        return $revision;
    }
}
