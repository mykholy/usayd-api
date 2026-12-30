<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Booking\Application\Actions\ReserveBooking;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Ports\BookingReader;
use App\Modules\Booking\Application\Queries\FindAvailableSlots;
use App\Modules\Booking\Application\Queries\ListScopedBookings;
use App\Modules\Booking\Domain\SlotInterval;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Application\Actions\SaveTeacherReportDraft;
use App\Modules\Classroom\Application\DTOs\TeacherReportDraft;
use App\Modules\Classroom\Application\Queries\GetOwnPublishedReport;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Payments\Application\Queries\ListOwnSubscriptions;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CoreAdaptersAndMigrationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_six_ports_work_against_mysql_with_isolation_and_locking(): void
    {
        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $startsAt = $now->modify('+2 hours')->setTime((int) $now->modify('+2 hours')->format('H'), 0, 0);
        $endsAt = $startsAt->modify('+45 minutes');

        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $otherLearner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => true]);
        $program = Program::query()->create(['slug' => 'hifz-1', 'title_ar' => 'حفظ', 'title_en' => 'Hifz', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true, 'sort_order' => 1]);
        PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $program->id, 'code' => 'eg-hifz-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 150000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);

        AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'status' => 'open']);
        $sub = Subscription::query()->create(['learner_id' => $learner->id, 'program_id' => $program->id, 'plan_code' => 'eg-hifz-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 2, 'currency_code' => 'EGP']);

        // 1. PricingPlanQuoteReader contract
        $quotePlan = $this->app->make(PricingPlanQuoteReader::class)->findActivePlanForQuote('eg-hifz-8', 'EG');
        $this->assertSame(150000, $quotePlan['unit_amount_minor']);

        // 2. FindAvailableSlots (AvailableSlotReader)
        $slotRange = new SlotInterval($now, $endsAt->modify('+1 hour'));
        $slots = (new FindAvailableSlots($this->app->make(AvailableSlotReader::class), 86400, 50))
            ->execute($learner->id, 'learner', (string) $program->id, (string) $teacher->id, $slotRange, 10, $now);
        $this->assertCount(1, $slots);

        // 3. ListOwnSubscriptions (SubscriptionReader)
        $subs = $this->app->make(ListOwnSubscriptions::class)->execute($learner->id, 'learner', 10);
        $this->assertCount(1, $subs);
        $this->assertSame([], $this->app->make(ListOwnSubscriptions::class)->execute($otherLearner->id, 'learner', 10));

        // 4. ReserveBooking (BookingReservationTransaction) + credit decrement + double-book rejection
        $reservation = new BookingReservation($learner->id, (string) $teacher->id, (string) $program->id, (string) $sub->id, new SlotInterval($startsAt, $endsAt), 'key-12345678');
        $bookingId = $this->app->make(ReserveBooking::class)->execute($learner->id, 'learner', $reservation, $now);
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        try {
            $this->app->make(ReserveBooking::class)->execute($learner->id, 'learner', $reservation, $now);
            $this->fail('Expected double booking rejection');
        } catch (DomainException $e) {
            $this->assertSame('booking_slot_unavailable', $e->getMessage());
        }

        // 5. ListScopedBookings (BookingReader)
        $listBookings = new ListScopedBookings($this->app->make(BookingReader::class));
        $this->assertCount(1, $listBookings->execute($learner->id, 'learner', $now, $endsAt->modify('+1 hour'), 10));
        $this->assertCount(1, $listBookings->execute($teacher->id, 'teacher', $now, $endsAt->modify('+1 hour'), 10));
        $this->assertSame([], $listBookings->execute($otherLearner->id, 'learner', $now, $endsAt->modify('+1 hour'), 10));

        // 6. SaveTeacherReportDraft + GetOwnPublishedReport privacy
        $writer = $this->app->make(SaveTeacherReportDraft::class);
        $rev1 = $writer->execute($teacher->id, 'teacher', new TeacherReportDraft($bookingId, 'present', ['1:1-7' => 'good'], 'Draft note', ['Review Fatiha'], 0));
        $this->assertSame(1, $rev1);
        $this->assertNull($this->app->make(GetOwnPublishedReport::class)->execute($learner->id, 'learner', $bookingId));

        LessonReport::query()->where('booking_id', (int) $bookingId)->update(['status' => 'published', 'published_at' => now()]);
        $published = $this->app->make(GetOwnPublishedReport::class)->execute($learner->id, 'learner', $bookingId);
        $this->assertSame('approved', $published?->state);
        $this->assertNull($this->app->make(GetOwnPublishedReport::class)->execute($otherLearner->id, 'learner', $bookingId));
    }

    public function test_core_mvp_migrations_rollback_and_rerun_cleanly(): void
    {
        foreach ([
            'database/migrations/2026_12_30_000040_create_educational_chat_tables.php',
            'database/migrations/2026_12_28_000030_add_classroom_evaluation_and_session_events.php',
            'database/migrations/2026_12_27_000021_create_payment_transactions_and_webhook_events_tables.php',
            'database/migrations/2026_12_27_000020_create_lesson_attendances_table.php',
            'database/migrations/2026_12_27_000019_allow_rebooking_released_slots.php',
            'database/migrations/2026_12_27_000014_create_lesson_reports_table.php',
            'database/migrations/2026_12_27_000013_create_bookings_table.php',
            'database/migrations/2026_12_27_000012_create_subscriptions_table.php',
            'database/migrations/2026_12_27_000011_create_availability_slots_table.php',
            'database/migrations/2026_12_27_000010_create_teacher_profiles_table.php',
        ] as $path) {
            Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
        }
        $this->assertFalse(Schema::hasTable('chat_message_reports') || Schema::hasTable('chat_messages') || Schema::hasTable('conversation_participants') || Schema::hasTable('conversations') || Schema::hasTable('lesson_session_events') || Schema::hasTable('payment_webhook_events') || Schema::hasTable('payment_transactions') || Schema::hasTable('lesson_attendances') || Schema::hasTable('lesson_reports') || Schema::hasTable('bookings') || Schema::hasTable('subscriptions') || Schema::hasTable('availability_slots') || Schema::hasTable('teacher_profiles'));
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('teacher_profiles') && Schema::hasTable('availability_slots') && Schema::hasTable('subscriptions') && Schema::hasTable('bookings') && Schema::hasTable('lesson_reports') && Schema::hasTable('lesson_attendances') && Schema::hasTable('lesson_session_events') && Schema::hasTable('payment_transactions') && Schema::hasTable('payment_webhook_events') && Schema::hasTable('conversations') && Schema::hasTable('conversation_participants') && Schema::hasTable('chat_messages') && Schema::hasTable('chat_message_reports'));
    }
}
