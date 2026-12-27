<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Persistence;

use App\Models\AuditEvent;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Classroom\Application\DTOs\TeacherReportDraft;
use App\Modules\Classroom\Application\Ports\TeacherReportWriter;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Support\Database\ResilientTransaction;
use DomainException;

final class EloquentTeacherReportWriter implements TeacherReportWriter
{
    public function __construct(private readonly LessonBookingAccess $bookings) {}

    public function saveAssignedDraft(int $teacherAccountId, TeacherReportDraft $draft): int
    {
        if (! ctype_digit($draft->lessonId)) {
            throw new DomainException('report_lesson_not_found');
        }

        return ResilientTransaction::run(function () use ($teacherAccountId, $draft): int {
            $booking = $this->bookings->findBooking((int) $draft->lessonId, true);
            if ($booking === null || $booking['teacher_id'] !== $teacherAccountId) {
                throw new DomainException('report_write_scope_denied');
            }

            $report = LessonReport::query()->where('booking_id', $booking['id'])->lockForUpdate()->first();
            if ($report !== null && $report->status === 'published') {
                throw new DomainException('report_already_published');
            }

            $currentRevision = $report !== null ? (int) $report->revision : 0;
            if ($currentRevision !== $draft->expectedRevision) {
                throw new DomainException('report_stale_revision');
            }

            $nextRevision = $currentRevision + 1;
            $homeworkText = implode("\n", $draft->homework);

            if ($report === null) {
                $report = LessonReport::query()->create([
                    'booking_id' => $booking['id'],
                    'teacher_id' => $teacherAccountId,
                    'learner_id' => $booking['learner_id'],
                    'status' => 'draft',
                    'summary' => $draft->note,
                    'homework' => $homeworkText,
                    'attendance_status' => $draft->attendanceOutcome,
                    'revision' => $nextRevision,
                ]);
            } else {
                $report->update([
                    'summary' => $draft->note,
                    'homework' => $homeworkText,
                    'attendance_status' => $draft->attendanceOutcome,
                    'revision' => $nextRevision,
                ]);
            }

            AuditEvent::query()->create([
                'actor_id' => $teacherAccountId,
                'subject_type' => 'lesson_report',
                'subject_id' => (string) $report->id,
                'action' => 'lesson_report.draft_saved',
                'purpose' => 'Teacher report draft revision saved',
                'metadata' => ['booking_id' => $booking['id'], 'revision' => $nextRevision, 'ratings_count' => count($draft->ratings)],
            ]);

            return $nextRevision;
        });
    }
}
