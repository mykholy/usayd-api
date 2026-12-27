<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Application\Ports;

use App\Modules\Classroom\Application\DTOs\TeacherReportDraft;

interface TeacherReportWriter
{
    /**
     * Under one transaction, lock assignment and report, verify current teacher scope,
     * approved rubric/passage references and attendance outcome, compare expected revision,
     * and save the next draft revision with an audit event. Reject stale revision, reassignment,
     * unapproved references and published-report overwrite. No publishing through this port.
     */
    public function saveAssignedDraft(int $teacherAccountId, TeacherReportDraft $draft): int;
}
