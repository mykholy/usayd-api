<?php

declare(strict_types=1);

namespace Tests\Unit\Classroom;

use App\Modules\Classroom\Application\Actions\SaveTeacherReportDraft;
use App\Modules\Classroom\Application\DTOs\TeacherReportDraft;
use App\Modules\Classroom\Application\Ports\TeacherReportWriter;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class SaveTeacherReportDraftTest extends TestCase
{
    private function draft(): TeacherReportDraft
    {
        return new TeacherReportDraft('lesson-1', 'fixture-attendance', ['passage-1' => 'fixture-rating'], 'Teacher note', ['Review next lesson'], 2);
    }

    public function test_teacher_draft_is_forwarded_with_actor_and_revision(): void
    {
        $draft = $this->draft();
        $writer = $this->createMock(TeacherReportWriter::class);
        $writer->expects($this->once())->method('saveAssignedDraft')->with(7, $draft)->willReturn(3);

        $this->assertSame(3, (new SaveTeacherReportDraft($writer))->execute(7, 'teacher', $draft));
    }

    public function test_learner_cannot_write_report(): void
    {
        $writer = $this->createMock(TeacherReportWriter::class);
        $writer->expects($this->never())->method('saveAssignedDraft');
        $this->expectException(DomainException::class);

        (new SaveTeacherReportDraft($writer))->execute(7, 'learner', $this->draft());
    }

    public function test_assignment_denial_propagates_without_success(): void
    {
        $writer = $this->createMock(TeacherReportWriter::class);
        $writer->method('saveAssignedDraft')->willThrowException(new DomainException('assignment_denied'));
        $this->expectException(DomainException::class);

        (new SaveTeacherReportDraft($writer))->execute(7, 'teacher', $this->draft());
    }

    public function test_revision_must_advance(): void
    {
        $writer = $this->createMock(TeacherReportWriter::class);
        $writer->method('saveAssignedDraft')->willReturn(2);
        $this->expectException(UnexpectedValueException::class);

        (new SaveTeacherReportDraft($writer))->execute(7, 'teacher', $this->draft());
    }

    public function test_empty_rating_is_not_a_valid_draft_candidate(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TeacherReportDraft('lesson-1', 'fixture-attendance', [], 'Teacher note', ['Review next lesson'], 0);
    }
}
