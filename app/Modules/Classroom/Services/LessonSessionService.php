<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Services;

use App\Modules\Classroom\Domain\AttendanceCoverage;
use App\Modules\Classroom\Infrastructure\Models\LessonSessionEvent;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;

final class LessonSessionService
{
    public function __construct(private readonly AttendanceCoverage $coverage) {}

    public function recordEvent(
        int $bookingId,
        int $userId,
        string $role,
        string $eventType,
        string $provider = 'livekit',
        ?array $metadata = null,
    ): LessonSessionEvent {
        return LessonSessionEvent::query()->create([
            'booking_id' => $bookingId,
            'user_id' => $userId,
            'role' => $role,
            'event_type' => $eventType,
            'provider' => $provider,
            'occurred_at' => now()->utc(),
            'metadata' => $metadata,
        ]);
    }

    /**
     * Build a privacy-minimized participant presence list (no email/phone PII).
     *
     * @param  array{id: int, learner_id: int, teacher_id: int, starts_at: string, ends_at: string, status: string, meeting_url: string|null}  $booking
     * @return list<array{participant_id: string, role: string, display_label: string, presence: string, last_event_at: string|null, coverage_seconds: int}>
     */
    public function participantsSummary(array $booking): array
    {
        $events = LessonSessionEvent::query()
            ->where('booking_id', $booking['id'])
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        $byUser = $events->groupBy('user_id');

        $expected = [
            $booking['teacher_id'] => 'teacher',
            $booking['learner_id'] => 'learner',
        ];

        $result = [];
        $utc = new DateTimeZone('UTC');
        $lessonStart = (new DateTimeImmutable($booking['starts_at']))->setTimezone($utc)->getTimestamp();
        $lessonEnd = (new DateTimeImmutable($booking['ends_at']))->setTimezone($utc)->getTimestamp();
        $nowTs = (new DateTimeImmutable('now', $utc))->getTimestamp();

        $userIds = array_values(array_unique(array_merge(array_keys($expected), $byUser->keys()->map(fn ($id): int => (int) $id)->all())));

        foreach ($userIds as $userId) {
            /** @var Collection<int, LessonSessionEvent> $userEvents */
            $userEvents = $byUser->get($userId, collect());
            $last = $userEvents->last();
            $role = $expected[$userId] ?? ($last?->role ?? 'admin');

            $presence = 'expected';
            if ($last !== null) {
                $presence = match ($last->event_type) {
                    'joined', 'reconnected' => 'joined',
                    'left' => 'left',
                    default => 'expected',
                };
            }

            $coverageSeconds = $this->computeCoverageSeconds($lessonStart, $lessonEnd, $userEvents->all(), $nowTs);

            $result[] = [
                'participant_id' => (string) $userId,
                'role' => $role,
                'display_label' => (string) __("classroom.role_{$role}"),
                'presence' => $presence,
                'last_event_at' => $last?->occurred_at?->toIso8601String(),
                'coverage_seconds' => $coverageSeconds,
            ];
        }

        return $result;
    }

    /**
     * @param  array{id: int, starts_at: string, ends_at: string}  $booking
     */
    public function userCoverageSeconds(array $booking, int $userId): int
    {
        $events = LessonSessionEvent::query()
            ->where('booking_id', $booking['id'])
            ->where('user_id', $userId)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        if ($events->isEmpty()) {
            return 0;
        }

        $utc = new DateTimeZone('UTC');
        $lessonStart = (new DateTimeImmutable($booking['starts_at']))->setTimezone($utc)->getTimestamp();
        $lessonEnd = (new DateTimeImmutable($booking['ends_at']))->setTimezone($utc)->getTimestamp();
        $nowTs = (new DateTimeImmutable('now', $utc))->getTimestamp();

        return $this->computeCoverageSeconds($lessonStart, $lessonEnd, $events->all(), $nowTs);
    }

    /**
     * @param  list<LessonSessionEvent>  $events
     */
    private function computeCoverageSeconds(int $lessonStart, int $lessonEnd, array $events, int $nowTs): int
    {
        if ($lessonEnd <= $lessonStart || $events === []) {
            return 0;
        }

        $intervals = [];
        $openStart = null;

        foreach ($events as $event) {
            $ts = $event->occurred_at?->getTimestamp();
            if ($ts === null || $ts < 0) {
                continue;
            }

            if ($event->event_type === 'joined' || $event->event_type === 'reconnected') {
                if ($openStart === null) {
                    $openStart = $ts;
                }
            } elseif ($event->event_type === 'left' && $openStart !== null) {
                if ($ts > $openStart) {
                    $intervals[] = ['start' => $openStart, 'end' => $ts];
                }
                $openStart = null;
            }
        }

        if ($openStart !== null) {
            $capEnd = min($lessonEnd, $nowTs);
            if ($capEnd > $openStart) {
                $intervals[] = ['start' => $openStart, 'end' => $capEnd];
            }
        }

        if ($intervals === []) {
            return 0;
        }

        return $this->coverage->seconds($lessonStart, $lessonEnd, $intervals);
    }
}
