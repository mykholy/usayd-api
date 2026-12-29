<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Services;

use App\Modules\Classroom\Domain\JoinWindow;
use App\Modules\Classroom\Infrastructure\Models\LessonAttendance;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use DateTimeImmutable;
use DateTimeZone;

final class LessonDetailService
{
    public function __construct(
        private readonly LiveKitTokenGenerator $livekit,
        private readonly LessonSessionService $sessions,
    ) {}

    /**
     * Build non-JWT lesson detail payload with join eligibility, attendance, report summary, and non-PII participants.
     *
     * @param  array{id: int, learner_id: int, teacher_id: int, starts_at: string, ends_at: string, status: string, meeting_url: string|null}  $booking
     * @return array<string, mixed>
     */
    public function buildDetail(array $booking, bool $viewerIsLearner): array
    {
        $utc = new DateTimeZone('UTC');
        $startsAt = (new DateTimeImmutable($booking['starts_at']))->setTimezone($utc);
        $endsAt = (new DateTimeImmutable($booking['ends_at']))->setTimezone($utc);
        $now = new DateTimeImmutable('now', $utc);
        $window = new JoinWindow($startsAt->modify('-15 minutes'), $endsAt);

        $windowStatus = 'open';
        $canJoin = true;
        if ($booking['status'] === 'cancelled') {
            $windowStatus = 'cancelled';
            $canJoin = false;
        } elseif (! $window->contains($now)) {
            $windowStatus = $now < $startsAt ? 'not_open' : 'closed';
            $canJoin = false;
        }

        $attendance = LessonAttendance::query()->where('booking_id', $booking['id'])->first();
        $report = LessonReport::query()->where('booking_id', $booking['id'])->first();
        $visibleReport = $report !== null && ($report->status === 'published' || ! $viewerIsLearner) ? $report : null;

        return [
            'id' => $booking['id'],
            'booking_id' => $booking['id'],
            'teacher_id' => $booking['teacher_id'],
            'learner_id' => $booking['learner_id'],
            'status' => $booking['status'],
            'attendance_state' => $attendance !== null ? 'verified' : 'pending',
            'starts_at' => $booking['starts_at'],
            'ends_at' => $booking['ends_at'],
            'meeting_url' => $booking['meeting_url'],
            'can_join' => $canJoin,
            'window_status' => $windowStatus,
            'recording_enabled' => false,
            'provider_status' => $this->livekit->isConfigured() ? 'ready' : 'unavailable',
            'teacher' => [
                'id' => $booking['teacher_id'],
                'role' => 'teacher',
                'display_label' => (string) __('classroom.role_teacher'),
            ],
            'learner' => [
                'id' => $booking['learner_id'],
                'role' => 'learner',
                'display_label' => (string) __('classroom.role_learner'),
            ],
            'attendance' => $attendance !== null ? [
                'status' => $attendance->status,
                'marked_at' => $attendance->marked_at?->toIso8601String(),
            ] : null,
            'report' => $visibleReport !== null ? [
                'id' => (int) $visibleReport->id,
                'status' => $visibleReport->status,
                'revision' => (int) $visibleReport->revision,
                'published_at' => $visibleReport->published_at?->toIso8601String(),
            ] : null,
            'participants' => $this->sessions->participantsSummary($booking),
        ];
    }
}
