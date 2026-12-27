<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\InAppNotification;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Services\Outbox\TransactionalOutboxService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

final class SendLessonRemindersCommand extends Command
{
    protected $signature = 'usayd:send-lesson-reminders {--minutes=60 : Upcoming reminder window in minutes}';

    protected $description = 'Create idempotent bilingual reminders for upcoming confirmed lessons';

    public function handle(TransactionalOutboxService $outbox): int
    {
        $minutes = max(5, min(1440, (int) $this->option('minutes')));
        $now = now()->utc();
        $until = $now->copy()->addMinutes($minutes);

        $bookings = Booking::query()
            ->where('status', 'confirmed')
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<=', $until)
            ->orderBy('starts_at')
            ->get();

        $created = 0;
        foreach ($bookings as $booking) {
            foreach (['learner' => (int) $booking->learner_id, 'teacher' => (int) $booking->teacher_id] as $role => $userId) {
                $key = "lesson-reminder-{$booking->id}-{$role}-{$userId}";
                if (InAppNotification::query()->where('idempotency_key', $key)->exists()) {
                    continue;
                }

                try {
                    $notification = InAppNotification::query()->create([
                        'user_id' => $userId,
                        'type' => 'lesson_reminder',
                        'idempotency_key' => $key,
                        'title_ar' => 'تذكير بموعد الدرس',
                        'title_en' => 'Upcoming lesson reminder',
                        'body_ar' => "لديك درس مؤكد قريباً (رقم الحجز #{$booking->id}).",
                        'body_en' => "You have a confirmed lesson starting soon (Booking #{$booking->id}).",
                        'data' => ['booking_id' => (int) $booking->id, 'starts_at' => $booking->starts_at?->toIso8601String(), 'role' => $role],
                    ]);
                    $outbox->record('lesson.reminder_created', 'booking', (string) $booking->id, [
                        'notification_id' => (int) $notification->id, 'user_id' => $userId, 'role' => $role,
                    ], ['idempotency_key' => $key]);
                    $created++;
                } catch (QueryException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1062 && $e->getCode() !== '23000') {
                        throw $e;
                    }
                }
            }
        }

        $this->info("Lesson reminders created: {$created}");

        return self::SUCCESS;
    }
}
