<?php

declare(strict_types=1);

namespace Tests\Unit\Classroom;

use App\Modules\Classroom\Application\DTOs\LessonReportRead;
use App\Modules\Classroom\Application\Ports\LessonReportReader;
use App\Modules\Classroom\Application\Queries\GetOwnPublishedReport;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class GetOwnPublishedReportTest extends TestCase
{
    public function test_approved_own_report_is_returned(): void
    {
        $report = new LessonReportRead('report-1', 'lesson-1', 7, 'approved', 'Teacher note');
        $reader = $this->createMock(LessonReportReader::class);
        $reader->expects($this->once())->method('approvedForLearner')->with(7, 'lesson-1')->willReturn($report);

        $this->assertSame($report, (new GetOwnPublishedReport($reader))->execute(7, 'learner', 'lesson-1'));
    }

    public function test_missing_report_has_no_content(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->method('approvedForLearner')->willReturn(null);

        $this->assertNull((new GetOwnPublishedReport($reader))->execute(7, 'learner', 'lesson-1'));
    }

    public function test_unapproved_report_is_rejected_even_if_reader_returns_it(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->method('approvedForLearner')->willReturn(new LessonReportRead('report-1', 'lesson-1', 7, 'draft', 'Private draft'));
        $this->expectException(UnexpectedValueException::class);

        (new GetOwnPublishedReport($reader))->execute(7, 'learner', 'lesson-1');
    }

    public function test_other_learner_report_is_rejected(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->method('approvedForLearner')->willReturn(new LessonReportRead('report-1', 'lesson-1', 8, 'approved', 'Private note'));
        $this->expectException(UnexpectedValueException::class);

        (new GetOwnPublishedReport($reader))->execute(7, 'learner', 'lesson-1');
    }

    public function test_teacher_role_cannot_access_learner_query(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->expects($this->never())->method('approvedForLearner');
        $this->expectException(DomainException::class);

        (new GetOwnPublishedReport($reader))->execute(7, 'teacher', 'lesson-1');
    }

    public function test_report_for_another_lesson_is_rejected_even_for_the_same_learner(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->expects($this->once())->method('approvedForLearner')->with(7, 'lesson-1')
            ->willReturn(new LessonReportRead('report-2', 'lesson-2', 7, 'approved', 'Another lesson note'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('report_reader_scope_violation');
        (new GetOwnPublishedReport($reader))->execute(7, 'learner', 'lesson-1');
    }

    public function test_invalid_actor_never_reaches_report_reader(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->expects($this->never())->method('approvedForLearner');

        $this->expectException(DomainException::class);
        (new GetOwnPublishedReport($reader))->execute(0, 'learner', 'lesson-1');
    }

    public function test_blank_lesson_identifier_never_reaches_report_reader(): void
    {
        $reader = $this->createMock(LessonReportReader::class);
        $reader->expects($this->never())->method('approvedForLearner');

        $this->expectException(InvalidArgumentException::class);
        (new GetOwnPublishedReport($reader))->execute(7, 'learner', '   ');
    }
}
