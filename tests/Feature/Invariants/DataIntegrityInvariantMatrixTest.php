<?php

declare(strict_types=1);

namespace Tests\Feature\Invariants;

use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Booking\Domain\BookingStatus;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Infrastructure\Models\LessonAttendance;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cross-domain data integrity and invariant test matrix (USYD-745).
 * Exercises MySQL constraints, triggers, credit conservation, terminal states,
 * cross-account ownership isolation, audit immutability, and UTC ISO-8601 rules.
 */
final class DataIntegrityInvariantMatrixTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idemKey = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('inv-test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function makeProgram(string $slug = 'inv-prog'): Program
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

    public function test_active_slot_uniqueness_multiple_cancellations_and_history_fk_guard(): void
    {
        $prog = $this->makeProgram('inv-slot');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(2)->startOfHour();

        $slot = AvailabilitySlot::query()->create([
            'teacher_id' => $teacher->id,
            'program_id' => $prog->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(45),
            'status' => 'open',
        ]);

        // Cancel twice in sequence on the same slot -> multiple cancelled rows allowed.
        $b1 = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id])->assertCreated()->json('data.id');
        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/cancel")->assertOk();
        $b2 = $this->api($l2, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id])->assertCreated()->json('data.id');
        $this->api($l2, 'POST', "/api/v1/bookings/{$b2}/cancel")->assertOk();
        $b3 = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id])->assertCreated()->json('data.id');

        $this->assertSame(2, Booking::query()->where('slot_id', $slot->id)->where('status', 'cancelled')->count());
        $this->assertSame(1, Booking::query()->where('slot_id', $slot->id)->where('status', 'confirmed')->count());
        $this->assertSame('reserved', $slot->fresh()->status);

        // InnoDB rejects second non-cancelled booking for every active status.
        foreach (['pending', 'confirmed', 'completed'] as $activeStatus) {
            try {
                Booking::query()->create([
                    'learner_id' => $l2->id,
                    'teacher_id' => $teacher->id,
                    'slot_id' => $slot->id,
                    'program_id' => $prog->id,
                    'starts_at' => $start,
                    'ends_at' => $start->copy()->addMinutes(45),
                    'status' => $activeStatus,
                ]);
                $this->fail("Expected bookings_active_slot_id_unique violation for status={$activeStatus}");
            } catch (QueryException $e) {
                $this->assertSame(1062, (int) ($e->errorInfo[1] ?? 0));
            }
        }

        // Release slot and verify historical cancelled booking still protects against hard deletion.
        $this->api($l1, 'POST', "/api/v1/bookings/{$b3}/cancel")->assertOk();
        $this->assertSame('open', $slot->fresh()->status);
        $this->api($teacher, 'DELETE', "/api/v1/teacher/availability/{$slot->id}")
            ->assertConflict()
            ->assertJsonPath('reason', 'availability_slot_has_history');
    }

    public function test_credit_conservation_and_non_negative_db_constraint(): void
    {
        $prog = $this->makeProgram('inv-credit');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $base = now()->utc()->addDays(3)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $s3 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(4), 'ends_at' => $base->copy()->addHours(4)->addMinutes(45), 'status' => 'open']);

        $sub = Subscription::query()->create([
            'learner_id' => $learner->id,
            'program_id' => $prog->id,
            'plan_code' => 'eg-2',
            'status' => SubscriptionState::Active->value,
            'credits_remaining' => 2,
            'currency_code' => 'EGP',
        ]);

        // Conservation cycle: 2 -> 1 -> 2 -> 1 -> 0 -> exhausted (409, stays 0) -> cancel -> 1.
        $b1 = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id, 'subscription_id' => $sub->id], 'inv-b1')->assertCreated()->json('data.id');
        $this->assertSame(1, $sub->fresh()->credits_remaining);
        $this->api($learner, 'POST', "/api/v1/bookings/{$b1}/cancel", [], 'inv-c1')->assertOk();
        $this->assertSame(2, $sub->fresh()->credits_remaining);

        $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id, 'subscription_id' => $sub->id], 'inv-b1-re')->assertCreated();
        $b2 = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s2->id, 'subscription_id' => $sub->id], 'inv-b2')->assertCreated()->json('data.id');
        $this->assertSame(0, $sub->fresh()->credits_remaining);

        $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $s3->id, 'subscription_id' => $sub->id], 'inv-b3')->assertConflict()->assertJsonPath('reason', 'booking_entitlement_unavailable');
        $this->assertSame(0, $sub->fresh()->credits_remaining);
        $this->assertSame('open', $s3->fresh()->status);

        $this->api($learner, 'POST', "/api/v1/bookings/{$b2}/cancel", [], 'inv-c2')->assertOk();
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Database UNSIGNED constraint blocks negative credit balance even outside the app layer.
        try {
            DB::table('subscriptions')->where('id', $sub->id)->update(['credits_remaining' => -1]);
            $this->fail('Expected MySQL 1264 out-of-range error for negative credits_remaining');
        } catch (QueryException $e) {
            $this->assertSame(1264, (int) ($e->errorInfo[1] ?? 0));
        }
    }

    public function test_terminal_states_cannot_transition_backwards_across_modules(): void
    {
        $prog = $this->makeProgram('inv-term');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(4)->startOfHour();
        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $start->copy()->addHours(2), 'ends_at' => $start->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $bCancelled = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $s1->id, 'program_id' => $prog->id, 'starts_at' => $s1->starts_at, 'ends_at' => $s1->ends_at, 'status' => BookingStatus::Cancelled->value]);

        // Booking: cancelled cannot be completed by markCompleted(), cancelled again, or rescheduled.
        $this->app->make(LessonBookingAccess::class)->markCompleted((int) $bCancelled->id);
        $this->assertSame(BookingStatus::Cancelled->value, $bCancelled->fresh()->status);
        $this->api($learner, 'POST', "/api/v1/bookings/{$bCancelled->id}/cancel")->assertConflict();
        $this->api($learner, 'POST', "/api/v1/bookings/{$bCancelled->id}/reschedule", ['slot_id' => $s2->id])->assertConflict();
        $this->api($teacher, 'POST', "/api/v1/lessons/{$bCancelled->id}/attendance", ['status' => 'present'])->assertConflict();

        // Booking: completed is terminal.
        $s3 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $start->copy()->addHours(4), 'ends_at' => $start->copy()->addHours(4)->addMinutes(45), 'status' => 'reserved']);
        $bDone = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $s3->id, 'program_id' => $prog->id, 'starts_at' => $s3->starts_at, 'ends_at' => $s3->ends_at, 'status' => BookingStatus::Completed->value]);
        $this->api($learner, 'POST', "/api/v1/bookings/{$bDone->id}/cancel")->assertConflict();
        $this->api($learner, 'POST', "/api/v1/bookings/{$bDone->id}/reschedule", ['slot_id' => $s2->id])->assertConflict();

        // Subscription terminal states have zero outgoing edges.
        foreach ([SubscriptionState::Expired, SubscriptionState::Cancelled, SubscriptionState::Refunded, SubscriptionState::PartiallyRefunded, SubscriptionState::Suspended] as $terminal) {
            foreach (SubscriptionState::cases() as $next) {
                $this->assertFalse($terminal->allowsTransitionTo($next), "{$terminal->value} must not transition to {$next->value}");
            }
        }

        // Published LessonReport cannot be reverted to draft or overwritten by teacher.
        $this->api($teacher, 'POST', "/api/v1/lessons/{$bDone->id}/report", [
            'summary' => 'Published summary',
            'attendance_status' => 'present',
            'status' => 'published',
        ])->assertCreated()->assertJsonPath('data.status', 'published');
        $this->api($teacher, 'POST', "/api/v1/lessons/{$bDone->id}/report", [
            'summary' => 'Attempted revert',
            'attendance_status' => 'absent',
            'status' => 'draft',
        ])->assertConflict();
        $this->assertSame('published', LessonReport::query()->where('booking_id', $bDone->id)->value('status'));
        $this->assertSame('Published summary', LessonReport::query()->where('booking_id', $bDone->id)->value('summary'));
    }

    public function test_cross_account_ownership_isolation_and_draft_privacy(): void
    {
        $prog = $this->makeProgram('inv-iso');
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(2)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $prog->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'open']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $prog->id, 'starts_at' => $start->copy()->addHours(2), 'ends_at' => $start->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $b1 = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id])->assertCreated()->json('data.id');

        // Foreign learner isolation.
        $this->api($l2, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($l2, 'POST', "/api/v1/bookings/{$b1}/cancel")->assertForbidden();
        $this->api($l2, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $s2->id])->assertForbidden();
        $this->api($l2, 'GET', "/api/v1/lessons/{$b1}/attendance")->assertForbidden();
        $this->api($l2, 'GET', "/api/v1/lessons/{$b1}/report")->assertForbidden();
        $this->api($l2, 'GET', "/api/v1/learners/{$l1->id}/progress")->assertForbidden();

        // Foreign teacher isolation.
        $this->api($t2, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($t2, 'GET', "/api/v1/teacher/availability?teacher_id={$t1->id}")->assertForbidden();
        $this->api($t2, 'DELETE', "/api/v1/teacher/availability/{$s2->id}")->assertForbidden();
        $this->api($t2, 'POST', "/api/v1/bookings/{$b1}/cancel")->assertForbidden();
        $this->api($t2, 'POST', "/api/v1/lessons/{$b1}/attendance", ['status' => 'present'])->assertForbidden();
        $this->api($t2, 'POST', "/api/v1/lessons/{$b1}/report", ['summary' => 'x', 'attendance_status' => 'present', 'status' => 'draft'])->assertForbidden();

        // Draft report privacy for owner learner.
        $this->api($t1, 'PUT', "/api/v1/lessons/{$b1}/report-draft", ['summary' => 'Private draft', 'attendance_status' => 'excused', 'status' => 'draft', 'expected_revision' => 0])->assertCreated();
        $this->api($l1, 'GET', "/api/v1/lessons/{$b1}/report")->assertNotFound();

        // Attendance idempotency keeps single row per booking.
        $this->api($t1, 'POST', "/api/v1/lessons/{$b1}/attendance", ['status' => 'excused'], 'att-inv-1')->assertCreated();
        $this->api($t1, 'POST', "/api/v1/lessons/{$b1}/attendance", ['status' => 'present'], 'att-inv-2')->assertOk();
        $this->assertSame(1, LessonAttendance::query()->where('booking_id', $b1)->count());
        $this->assertSame(BookingStatus::Completed->value, Booking::query()->findOrFail($b1)->status);
    }

    public function test_audit_immutability_utc_serialization_and_recording_off_invariant(): void
    {
        $prog = $this->makeProgram('inv-audit');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $liveStart = now()->utc()->subMinutes(5);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $liveStart, 'ends_at' => $liveStart->copy()->addMinutes(45), 'status' => 'reserved']);
        $booking = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $prog->id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'status' => 'confirmed']);

        // Join response never enables recording.
        $join = $this->api($learner, 'POST', "/api/v1/lessons/{$booking->id}/join")->assertOk()->json('data');
        $this->assertArrayHasKey('recording_enabled', $join);
        $this->assertFalse($join['recording_enabled']);
        if (isset($join['livekit'])) {
            $this->assertFalse($join['livekit']['recording_enabled'] ?? true);
        }

        // Booking serialization stays UTC ISO-8601 even when display timezone is requested.
        $row = $this->api($learner, 'GET', '/api/v1/bookings?timezone=Africa/Cairo')->assertOk()->json('data.0');
        $this->assertStringEndsWith('+00:00', $row['starts_at']);
        $this->assertStringEndsWith('+00:00', $row['ends_at']);
        $this->assertSame('Africa/Cairo', $row['display_timezone']);

        // AuditEvent created on attendance is immutable at MySQL trigger level (DELETE & UPDATE blocked).
        $this->api($t = $teacher, 'POST', "/api/v1/lessons/{$booking->id}/attendance", ['status' => 'present'])->assertCreated();
        $event = AuditEvent::query()->where('subject_type', 'lesson_attendance')->latest('id')->firstOrFail();

        foreach ([
            fn () => DB::table('audit_events')->where('id', $event->id)->delete(),
            fn () => DB::table('audit_events')->where('id', $event->id)->update(['action' => 'tampered']),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('Expected MySQL immutability trigger to block audit_events mutation');
            } catch (QueryException $e) {
                $this->assertSame('45000', (string) $e->getCode());
            }
        }
        $this->assertSame('lesson_attendance.recorded', $event->fresh()->action);
    }
}
