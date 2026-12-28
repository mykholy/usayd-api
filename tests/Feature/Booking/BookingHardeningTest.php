<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class BookingHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idemKey = null, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
        ];
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function makeProgram(string $slug = 'harden-p'): Program
    {
        return Program::query()->create([
            'slug' => $slug,
            'title_ar' => 'برنامج',
            'title_en' => 'Program',
            'summary_ar' => 'ملخص',
            'summary_en' => 'Summary',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'level' => 'beginner',
            'audience' => 'adult',
            'duration_minutes' => 45,
            'is_published' => true,
        ]);
    }

    public function test_active_slot_unique_index_prevents_double_active_but_allows_rebook_after_cancel(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(2)->startOfHour();
        $slot = AvailabilitySlot::query()->create([
            'teacher_id' => $teacher->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(45),
            'status' => 'open',
        ]);

        $b1 = Booking::query()->create([
            'learner_id' => $l1->id,
            'teacher_id' => $teacher->id,
            'slot_id' => $slot->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(45),
            'status' => 'confirmed',
        ]);

        try {
            Booking::query()->create([
                'learner_id' => $l2->id,
                'teacher_id' => $teacher->id,
                'slot_id' => $slot->id,
                'starts_at' => $start,
                'ends_at' => $start->copy()->addMinutes(45),
                'status' => 'confirmed',
            ]);
            $this->fail('Expected bookings_active_slot_id_unique violation');
        } catch (QueryException $e) {
            $this->assertSame(1062, (int) ($e->errorInfo[1] ?? 0));
        }

        $b1->update(['status' => 'cancelled']);

        // Rebooking the released slot succeeds at the DB level once prior booking is cancelled.
        $b2 = Booking::query()->create([
            'learner_id' => $l2->id,
            'teacher_id' => $teacher->id,
            'slot_id' => $slot->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(45),
            'status' => 'confirmed',
        ]);

        $this->assertNotSame($b1->id, $b2->id);
    }

    public function test_booking_store_guards_overlap_inactive_teacher_null_program_and_writes_audit(): void
    {
        $prog = $this->makeProgram();
        $activeTeacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $suspendedTeacher = User::factory()->create(['role' => 'teacher', 'status' => 'suspended']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $base = now()->utc()->addDays(3)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $activeTeacher->id, 'program_id' => $prog->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $overlapTeacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $sOverlap = AvailabilitySlot::query()->create(['teacher_id' => $overlapTeacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addMinutes(15), 'ends_at' => $base->copy()->addMinutes(60), 'status' => 'open']);
        $sSuspended = AvailabilitySlot::query()->create(['teacher_id' => $suspendedTeacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(3), 'ends_at' => $base->copy()->addHours(3)->addMinutes(45), 'status' => 'open']);
        $sNullProgram = AvailabilitySlot::query()->create(['teacher_id' => $activeTeacher->id, 'program_id' => null, 'starts_at' => $base->copy()->addHours(5), 'ends_at' => $base->copy()->addHours(5)->addMinutes(45), 'status' => 'open']);

        $sub = Subscription::query()->create([
            'learner_id' => $l1->id,
            'program_id' => $prog->id,
            'plan_code' => 'eg-8',
            'status' => SubscriptionState::Active->value,
            'credits_remaining' => 2,
            'currency_code' => 'EGP',
        ]);

        // Inactive teacher slot is hidden from available-slots and rejected on booking.
        $from = urlencode(now()->utc()->addHour()->toIso8601String());
        $to = urlencode(now()->utc()->addDays(5)->toIso8601String());
        $availableIds = array_column($this->api($l1, 'GET', "/api/v1/booking/available-slots?from={$from}&to={$to}")->assertOk()->json('data'), 'id');
        $this->assertNotContains($sSuspended->id, $availableIds);
        $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $sSuspended->id], null, 'ar')
            ->assertConflict()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('reason', 'booking_teacher_unavailable')
            ->assertJsonPath('detail', __('booking.errors.booking_teacher_unavailable', [], 'ar'));

        // Successful booking with subscription emits audit event.
        $bookingId = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id, 'subscription_id' => $sub->id], 'sub-book-1')
            ->assertCreated()
            ->json('data.id');
        $this->assertTrue(AuditEvent::query()->where('subject_type', 'booking')->where('subject_id', (string) $bookingId)->where('action', 'booking.created')->exists());
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Overlapping slot with another teacher is rejected for the same learner (and credit is NOT decremented).
        $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $sOverlap->id, 'subscription_id' => $sub->id], 'sub-overlap-1', 'en')
            ->assertConflict()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('reason', 'booking_learner_overlap');
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Null-program slot works with an active subscription instead of failing on program_id='0'.
        $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $sNullProgram->id, 'subscription_id' => $sub->id], 'sub-null-prog')
            ->assertCreated();
        $this->assertSame(0, $sub->fresh()->credits_remaining);
    }

    public function test_reschedule_and_cancel_enforce_future_program_status_and_overlap_guards(): void
    {
        $p1 = $this->makeProgram('p1');
        $p2 = $this->makeProgram('p2');
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $base = now()->utc()->addDays(4)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $sPast = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => now()->utc()->subHours(2), 'ends_at' => now()->utc()->subHour(), 'status' => 'open']);
        $sWrongProg = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p2->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $sOther = AvailabilitySlot::query()->create(['teacher_id' => $t2->id, 'program_id' => $p1->id, 'starts_at' => $base->copy()->addHours(4), 'ends_at' => $base->copy()->addHours(4)->addMinutes(45), 'status' => 'open']);
        $sOverlap = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => $base->copy()->addHours(4)->addMinutes(15), 'ends_at' => $base->copy()->addHours(5), 'status' => 'open']);

        $b1 = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id])->assertCreated()->json('data.id');
        $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $sOther->id])->assertCreated();

        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $sPast->id])
            ->assertConflict()
            ->assertJsonPath('reason', 'booking_slot_elapsed');

        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $sWrongProg->id])
            ->assertConflict()
            ->assertJsonPath('reason', 'booking_program_mismatch');

        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $sOverlap->id])
            ->assertConflict()
            ->assertJsonPath('reason', 'booking_learner_overlap');

        // Booking that already started cannot be cancelled/rescheduled by learner, but admin can cancel.
        $startedSlot = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => now()->utc()->subMinutes(10), 'ends_at' => now()->utc()->addMinutes(35), 'status' => 'reserved']);
        $startedBooking = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $startedSlot->id, 'program_id' => $p1->id, 'starts_at' => $startedSlot->starts_at, 'ends_at' => $startedSlot->ends_at, 'status' => 'confirmed']);

        $this->api($l1, 'POST', "/api/v1/bookings/{$startedBooking->id}/cancel")
            ->assertConflict()
            ->assertJsonPath('reason', 'booking_already_started');
        $this->api($admin, 'POST', "/api/v1/bookings/{$startedBooking->id}/cancel", ['reason' => 'admin override'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // Booking index status filter.
        $this->api($l1, 'GET', '/api/v1/bookings?status=cancelled')->assertOk()->assertJsonPath('meta.total', 1);
        $this->api($l1, 'GET', '/api/v1/bookings?status=confirmed')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_cancel_restores_credit_once_and_skips_cancelled_subscription(): void
    {
        $prog = $this->makeProgram('restore-p');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $base = now()->utc()->addDays(5)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $sub = Subscription::query()->create([
            'learner_id' => $learner->id,
            'program_id' => $prog->id,
            'plan_code' => 'eg-8',
            'status' => SubscriptionState::Active->value,
            'credits_remaining' => 2,
            'currency_code' => 'EGP',
        ]);

        // Book -> credits 2 -> 1
        $b1 = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id, 'subscription_id' => $sub->id], 'res-book-1')
            ->assertCreated()->json('data.id');
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Cancel -> credits 1 -> 2, slot open, audit metadata credit_restored=true
        $this->api($learner, 'POST', "/api/v1/bookings/{$b1}/cancel", ['reason' => 'change'], 'res-cancel-1')
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(2, $sub->fresh()->credits_remaining);
        $this->assertSame('open', $s1->fresh()->status);

        $audit = AuditEvent::query()->where('subject_type', 'booking')->where('subject_id', (string) $b1)->where('action', 'booking.cancelled')->latest('id')->firstOrFail();
        $this->assertTrue((bool) ($audit->metadata['credit_restored'] ?? false));

        // Idempotent replay & non-idempotent retry must NOT double-restore credit.
        $this->api($learner, 'POST', "/api/v1/bookings/{$b1}/cancel", ['reason' => 'change'], 'res-cancel-1')
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->api($learner, 'POST', "/api/v1/bookings/{$b1}/cancel")->assertConflict();
        $this->assertSame(2, $sub->fresh()->credits_remaining);

        // Rebooking the released slot succeeds and consumes 1 credit (2 -> 1).
        $b2 = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id, 'subscription_id' => $sub->id], 'res-rebook-1')
            ->assertCreated()->json('data.id');
        $this->assertNotSame($b1, $b2);
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Cancelling a booking tied to a CANCELLED subscription still releases the slot without re-crediting.
        $b3 = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s2->id, 'subscription_id' => $sub->id], 'res-book-2')
            ->assertCreated()->json('data.id');
        $this->assertSame(0, $sub->fresh()->credits_remaining);
        $sub->update(['status' => SubscriptionState::Cancelled->value]);

        $this->api($learner, 'POST', "/api/v1/bookings/{$b3}/cancel", ['reason' => 'late'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, $sub->fresh()->credits_remaining);
        $this->assertSame('open', $s2->fresh()->status);

        $audit3 = AuditEvent::query()->where('subject_type', 'booking')->where('subject_id', (string) $b3)->where('action', 'booking.cancelled')->latest('id')->firstOrFail();
        $this->assertFalse((bool) ($audit3->metadata['credit_restored'] ?? true));
    }
}
