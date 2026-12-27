<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Classroom\Application\Queries\GetOwnPublishedReport;
use App\Modules\Classroom\Domain\JoinWindow;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LessonController
{
    public function join(Request $request, string $lessonId, LessonBookingAccess $bookings): JsonResponse
    {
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
            throw ApiException::conflict('booking_cancelled');
        }

        $utc = new DateTimeZone('UTC');
        $startsAt = (new DateTimeImmutable($booking['starts_at']))->setTimezone($utc);
        $endsAt = (new DateTimeImmutable($booking['ends_at']))->setTimezone($utc);
        $now = new DateTimeImmutable('now', $utc);
        $window = new JoinWindow($startsAt->modify('-15 minutes'), $endsAt);

        if (! $window->contains($now)) {
            throw ApiException::conflict($now < $startsAt ? 'join_window_not_open' : 'join_window_closed');
        }

        return response()->json(['data' => [
            'booking_id' => $booking['id'], 'can_join' => true, 'window_status' => 'open',
            'starts_at' => $booking['starts_at'], 'ends_at' => $booking['ends_at'], 'meeting_url' => $booking['meeting_url'],
        ]]);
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

    public function saveReport(Request $request, string $lessonId, LessonBookingAccess $bookings): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }
        if (! ctype_digit($lessonId)) {
            throw ApiException::notFound();
        }

        $v = $request->validate([
            'summary' => ['required', 'string', 'min:1', 'max:5000'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'next_steps' => ['nullable', 'string', 'max:2000'],
            'homework' => ['nullable', 'string', 'max:2000'],
            'attendance_status' => ['required', 'string', 'in:present,late,absent,excused'],
            'status' => ['required', 'string', 'in:draft,published'],
        ]);

        $report = ResilientTransaction::run(function () use ($bookings, $lessonId, $user, $v): LessonReport {
            $booking = $bookings->findBooking((int) $lessonId, true);
            if ($booking === null) {
                throw ApiException::notFound();
            }
            if (! $user->isAdmin() && $booking['teacher_id'] !== (int) $user->id) {
                throw ApiException::forbidden();
            }

            $existing = LessonReport::query()->where('booking_id', $booking['id'])->lockForUpdate()->first();
            if ($existing !== null && $existing->status === 'published' && ! $user->isAdmin()) {
                throw ApiException::conflict('report_already_published');
            }

            $payload = [
                'teacher_id' => $booking['teacher_id'], 'learner_id' => $booking['learner_id'],
                'summary' => $v['summary'], 'strengths' => $v['strengths'] ?? null,
                'next_steps' => $v['next_steps'] ?? null, 'homework' => $v['homework'] ?? null,
                'attendance_status' => $v['attendance_status'], 'status' => $v['status'],
                'revision' => ($existing?->revision ?? 0) + 1,
                'published_at' => $v['status'] === 'published' ? ($existing?->published_at ?? now()) : null,
            ];

            $saved = $existing === null
                ? LessonReport::query()->create(['booking_id' => $booking['id']] + $payload)
                : tap($existing)->update($payload);

            AuditEvent::query()->create([
                'actor_id' => $user->id, 'subject_type' => 'lesson_report', 'subject_id' => (string) $saved->id,
                'action' => $v['status'] === 'published' ? 'lesson_report.published' : 'lesson_report.draft_saved',
                'purpose' => 'Lesson report saved via API', 'metadata' => ['booking_id' => $booking['id'], 'revision' => $saved->revision],
            ]);

            return $saved;
        });

        return response()->json(['data' => $this->serialize($report)], $report->wasRecentlyCreated ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function serialize(LessonReport $r): array
    {
        return [
            'id' => (int) $r->id, 'booking_id' => (int) $r->booking_id, 'teacher_id' => (int) $r->teacher_id, 'learner_id' => (int) $r->learner_id,
            'status' => $r->status, 'summary' => $r->summary, 'strengths' => $r->strengths, 'next_steps' => $r->next_steps,
            'homework' => $r->homework, 'attendance_status' => $r->attendance_status, 'revision' => (int) $r->revision,
            'published_at' => $r->published_at?->toIso8601String(),
        ];
    }
}
