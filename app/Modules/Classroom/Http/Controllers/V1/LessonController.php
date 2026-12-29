<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Classroom\Application\Queries\GetOwnPublishedReport;
use App\Modules\Classroom\Domain\JoinWindow;
use App\Modules\Classroom\Http\Requests\RecordAttendanceRequest;
use App\Modules\Classroom\Http\Requests\SaveLessonReportRequest;
use App\Modules\Classroom\Infrastructure\Models\LessonAttendance;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Classroom\Services\LearnerProgressService;
use App\Modules\Classroom\Services\LessonDetailService;
use App\Modules\Classroom\Services\LessonSessionService;
use App\Modules\Classroom\Services\LiveKitTokenGenerator;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LessonController
{
    public function show(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LessonDetailService $details,
    ): JsonResponse {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if (! $user->isAdmin() && (int) $user->id !== $booking['learner_id'] && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }

        return response()->json(['data' => $details->buildDetail($booking, $user->isLearner())]);
    }

    public function join(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LiveKitTokenGenerator $livekit,
        LessonSessionService $sessions,
    ): JsonResponse {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if (! $user->isAdmin() && (int) $user->id !== $booking['learner_id'] && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }
        if ($booking['status'] === 'cancelled') {
            throw new ApiException(409, 'BOOKING_CANCELLED', __('classroom.booking_cancelled'));
        }

        $utc = new DateTimeZone('UTC');
        $startsAt = (new DateTimeImmutable($booking['starts_at']))->setTimezone($utc);
        $endsAt = (new DateTimeImmutable($booking['ends_at']))->setTimezone($utc);
        $now = new DateTimeImmutable('now', $utc);
        $window = new JoinWindow($startsAt->modify('-15 minutes'), $endsAt);

        if (! $window->contains($now)) {
            $code = $now < $startsAt ? 'JOIN_WINDOW_NOT_OPEN' : 'JOIN_WINDOW_CLOSED';
            $key = $now < $startsAt ? 'classroom.join_window_not_open' : 'classroom.join_window_closed';

            throw new ApiException(409, $code, __($key));
        }

        $role = $user->isAdmin() ? 'admin' : ((int) $user->id === $booking['teacher_id'] ? 'teacher' : 'learner');
        $livekitPayload = $livekit->createJoinPayload($booking['id'], (int) $user->id, $role);

        $participants = ResilientTransaction::run(function () use ($sessions, $booking, $user, $role, $livekitPayload): array {
            $sessions->recordEvent(
                bookingId: $booking['id'],
                userId: (int) $user->id,
                role: $role,
                eventType: 'joined',
                provider: $livekitPayload !== null ? 'livekit' : 'unavailable',
                metadata: ['recording_enabled' => false],
            );

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'lesson_session',
                'subject_id' => (string) $booking['id'],
                'action' => 'lesson.joined',
                'purpose' => 'Authorized classroom join token issued',
                'metadata' => [
                    'role' => $role,
                    'provider' => $livekitPayload !== null ? 'livekit' : 'none',
                    'recording_enabled' => false,
                ],
            ]);

            return $sessions->participantsSummary($booking);
        });

        $data = [
            'booking_id' => $booking['id'],
            'can_join' => true,
            'window_status' => 'open',
            'starts_at' => $booking['starts_at'],
            'ends_at' => $booking['ends_at'],
            'meeting_url' => $booking['meeting_url'],
            'recording_enabled' => false,
            'provider_status' => $livekitPayload !== null ? 'ready' : 'unavailable',
            'participants' => $participants,
        ];

        if ($livekitPayload !== null) {
            $data['livekit'] = $livekitPayload;
        }

        return response()->json(['data' => $data]);
    }

    public function leave(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LessonSessionService $sessions,
    ): JsonResponse {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if (! $user->isAdmin() && (int) $user->id !== $booking['learner_id'] && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }

        $role = $user->isAdmin() ? 'admin' : ((int) $user->id === $booking['teacher_id'] ? 'teacher' : 'learner');

        $result = ResilientTransaction::run(function () use ($sessions, $booking, $user, $role): array {
            $event = $sessions->recordEvent(
                bookingId: $booking['id'],
                userId: (int) $user->id,
                role: $role,
                eventType: 'left',
            );

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'lesson_session',
                'subject_id' => (string) $booking['id'],
                'action' => 'lesson.left',
                'purpose' => 'Classroom participant departure recorded',
                'metadata' => ['role' => $role],
            ]);

            return [
                'booking_id' => $booking['id'],
                'left_at' => $event->occurred_at?->toIso8601String(),
                'coverage_seconds' => $sessions->userCoverageSeconds($booking, (int) $user->id),
                'participants' => $sessions->participantsSummary($booking),
            ];
        });

        return response()->json(['data' => $result]);
    }

    public function participants(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LessonSessionService $sessions,
    ): JsonResponse {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if (! $user->isAdmin() && (int) $user->id !== $booking['learner_id'] && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }

        return response()->json([
            'data' => [
                'booking_id' => $booking['id'],
                'recording_enabled' => false,
                'participants' => $sessions->participantsSummary($booking),
            ],
        ]);
    }

    public function showReport(Request $request, string $lessonId, LessonBookingAccess $bookings, GetOwnPublishedReport $learnerQuery): JsonResponse
    {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if ($user->isLearner()) {
            if ((int) $user->id !== $booking['learner_id']) {
                throw ApiException::forbidden();
            }
            if ($learnerQuery->execute((int) $user->id, 'learner', $lessonId) === null) {
                throw ApiException::notFound();
            }
            $report = LessonReport::query()->where('booking_id', $booking['id'])->where('status', 'published')->firstOrFail();

            return response()->json(['data' => $this->serialize($report)]);
        }

        if (! $user->isAdmin() && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }

        $report = LessonReport::query()->where('booking_id', $booking['id'])->first();
        if ($report === null) {
            throw ApiException::notFound();
        }

        return response()->json(['data' => $this->serialize($report)]);
    }

    public function saveReport(SaveLessonReportRequest $request, string $lessonId, LessonBookingAccess $bookings): JsonResponse
    {
        $v = $request->validated();

        return $this->persistReport($request, $lessonId, $bookings, $v, (string) $v['status']);
    }

    public function saveReportDraft(SaveLessonReportRequest $request, string $lessonId, LessonBookingAccess $bookings): JsonResponse
    {
        $v = $request->validated();

        return $this->persistReport($request, $lessonId, $bookings, $v, 'draft');
    }

    /** @param array<string, mixed> $v */
    private function persistReport(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        array $v,
        string $targetStatus,
    ): JsonResponse {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }

        $expectedRevision = array_key_exists('expected_revision', $v) && $v['expected_revision'] !== null
            ? (int) $v['expected_revision']
            : null;

        $report = ResilientTransaction::run(function () use ($bookings, $lessonId, $user, $v, $targetStatus, $expectedRevision): LessonReport {
            $booking = $bookings->findBooking((int) $lessonId, true);
            if ($booking === null) {
                throw ApiException::notFound();
            }
            if (! $user->isAdmin() && $booking['teacher_id'] !== (int) $user->id) {
                throw ApiException::forbidden();
            }

            $existing = LessonReport::query()->where('booking_id', $booking['id'])->lockForUpdate()->first();
            if ($existing !== null && $existing->status === 'published' && ! $user->isAdmin()) {
                throw new ApiException(409, 'REPORT_ALREADY_PUBLISHED', __('classroom.report_already_published'));
            }

            $currentRevision = $existing !== null ? (int) $existing->revision : 0;
            if ($expectedRevision !== null && $currentRevision !== $expectedRevision) {
                throw new ApiException(
                    409,
                    'REPORT_STALE_REVISION',
                    __('classroom.report_stale_revision'),
                    null,
                    [],
                    ['current_revision' => $currentRevision],
                );
            }

            $evaluation = array_key_exists('evaluation', $v)
                ? $v['evaluation']
                : $existing?->evaluation_json;

            $payload = [
                'teacher_id' => $booking['teacher_id'],
                'learner_id' => $booking['learner_id'],
                'summary' => $v['summary'],
                'strengths' => $v['strengths'] ?? null,
                'next_steps' => $v['next_steps'] ?? null,
                'homework' => $v['homework'] ?? null,
                'attendance_status' => $v['attendance_status'],
                'evaluation_json' => $evaluation,
                'status' => $targetStatus,
                'revision' => $currentRevision + 1,
                'published_at' => $targetStatus === 'published' ? ($existing?->published_at ?? now()) : null,
            ];

            $saved = $existing === null
                ? LessonReport::query()->create(['booking_id' => $booking['id']] + $payload)
                : tap($existing)->update($payload);

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'lesson_report',
                'subject_id' => (string) $saved->id,
                'action' => $targetStatus === 'published' ? 'lesson_report.published' : 'lesson_report.draft_saved',
                'purpose' => 'Lesson report saved via API',
                'metadata' => [
                    'booking_id' => $booking['id'],
                    'revision' => $saved->revision,
                    'has_evaluation' => $evaluation !== null,
                ],
            ]);

            return $saved;
        });

        return response()->json(['data' => $this->serialize($report)], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function showAttendance(
        Request $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LessonSessionService $sessions,
    ): JsonResponse {
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }
        $booking = $bookings->findBooking((int) $lessonId);
        if ($booking === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        if (! $user->isAdmin() && (int) $user->id !== $booking['learner_id'] && (int) $user->id !== $booking['teacher_id']) {
            throw ApiException::forbidden();
        }

        $attendance = LessonAttendance::query()->where('booking_id', $booking['id'])->first();
        if ($attendance === null) {
            throw ApiException::notFound();
        }

        return response()->json([
            'data' => $this->serializeAttendance(
                $attendance,
                $sessions->userCoverageSeconds($booking, $booking['learner_id']),
            ),
        ]);
    }

    public function recordAttendance(
        RecordAttendanceRequest $request,
        string $lessonId,
        LessonBookingAccess $bookings,
        LessonSessionService $sessions,
    ): JsonResponse {
        $user = $request->user();
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }

        $v = $request->validated();

        [$attendance, $coverageSeconds] = ResilientTransaction::run(function () use ($bookings, $sessions, $lessonId, $user, $v): array {
            $booking = $bookings->findBooking((int) $lessonId, true);
            if ($booking === null) {
                throw ApiException::notFound();
            }
            if (! $user->isAdmin() && $booking['teacher_id'] !== (int) $user->id) {
                throw ApiException::forbidden();
            }
            if ($booking['status'] === 'cancelled') {
                throw new ApiException(409, 'BOOKING_CANCELLED', __('classroom.booking_cancelled'));
            }

            $existing = LessonAttendance::query()->where('booking_id', $booking['id'])->lockForUpdate()->first();
            $payload = [
                'teacher_id' => $booking['teacher_id'],
                'learner_id' => $booking['learner_id'],
                'status' => $v['status'],
                'notes' => $v['notes'] ?? null,
                'marked_by' => (int) $user->id,
                'marked_at' => now()->utc(),
            ];

            $saved = $existing === null
                ? LessonAttendance::query()->create(['booking_id' => $booking['id']] + $payload)
                : tap($existing)->update($payload);

            $bookings->markCompleted($booking['id']);

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'lesson_attendance',
                'subject_id' => (string) $saved->id,
                'action' => 'lesson_attendance.recorded',
                'purpose' => 'Lesson attendance recorded and booking completed',
                'metadata' => ['booking_id' => $booking['id'], 'status' => $v['status']],
            ]);

            return [$saved, $sessions->userCoverageSeconds($booking, $booking['learner_id'])];
        });

        return response()->json(
            ['data' => $this->serializeAttendance($attendance, $coverageSeconds)],
            $attendance->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function myProgress(Request $request, LearnerProgressService $progress): JsonResponse
    {
        return response()->json(['data' => $progress->forLearner((int) $request->user()->id)]);
    }

    public function learnerProgress(Request $request, string $learnerId, LearnerProgressService $progress): JsonResponse
    {
        if (! ctype_digit($learnerId)) {
            throw ApiException::notFound();
        }
        $targetId = (int) $learnerId;
        $user = $request->user();

        $allowed = $user->isAdmin()
            || (int) $user->id === $targetId
            || ($user->isTeacher() && $progress->teacherAssignedToLearner((int) $user->id, $targetId));

        if (! $allowed) {
            throw ApiException::forbidden();
        }

        return response()->json(['data' => $progress->forLearner($targetId)]);
    }

    /** @return array<string, mixed> */
    private function serializeAttendance(LessonAttendance $a, int $coverageSeconds = 0): array
    {
        return [
            'id' => (int) $a->id,
            'booking_id' => (int) $a->booking_id,
            'teacher_id' => (int) $a->teacher_id,
            'learner_id' => (int) $a->learner_id,
            'status' => $a->status,
            'notes' => $a->notes,
            'marked_by' => (int) $a->marked_by,
            'marked_at' => $a->marked_at?->toIso8601String(),
            'coverage_seconds' => $coverageSeconds,
        ];
    }

    /** @return array<string, mixed> */
    private function serialize(LessonReport $r): array
    {
        return [
            'id' => (int) $r->id,
            'booking_id' => (int) $r->booking_id,
            'teacher_id' => (int) $r->teacher_id,
            'learner_id' => (int) $r->learner_id,
            'status' => $r->status,
            'summary' => $r->summary,
            'strengths' => $r->strengths,
            'next_steps' => $r->next_steps,
            'homework' => $r->homework,
            'attendance_status' => $r->attendance_status,
            'evaluation' => $r->evaluation_json,
            'revision' => (int) $r->revision,
            'published_at' => $r->published_at?->toIso8601String(),
        ];
    }
}
