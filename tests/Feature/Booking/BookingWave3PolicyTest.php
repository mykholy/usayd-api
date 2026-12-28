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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class BookingWave3PolicyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, $data, [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
        ]);
    }

    private function makeProgram(string $slug): Program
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

    public function test_timezone_display_serialization_and_history_filters(): void
    {
        $p1 = $this->makeProgram('w3-p1');
        $p2 = $this->makeProgram('w3-p2');
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);

        $pastStart = now()->utc()->subDays(2)->startOfHour();
        $future1 = now()->utc()->addDays(2)->startOfHour();
        $future2 = now()->utc()->addDays(4)->startOfHour();

        $sPast = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => $pastStart, 'ends_at' => $pastStart->copy()->addMinutes(45), 'status' => 'reserved']);
        $sF1 = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => $future1, 'ends_at' => $future1->copy()->addMinutes(45), 'status' => 'reserved']);
        $sF2 = AvailabilitySlot::query()->create(['teacher_id' => $t2->id, 'program_id' => $p2->id, 'starts_at' => $future2, 'ends_at' => $future2->copy()->addMinutes(45), 'status' => 'reserved']);
        AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $p1->id, 'starts_at' => $future2->copy()->addHours(2), 'ends_at' => $future2->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);

        $bPast = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $t1->id, 'slot_id' => $sPast->id, 'program_id' => $p1->id, 'starts_at' => $sPast->starts_at, 'ends_at' => $sPast->ends_at, 'status' => 'completed']);
        $bF1 = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $t1->id, 'slot_id' => $sF1->id, 'program_id' => $p1->id, 'starts_at' => $sF1->starts_at, 'ends_at' => $sF1->ends_at, 'status' => 'confirmed']);
        $bF2 = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $t2->id, 'slot_id' => $sF2->id, 'program_id' => $p2->id, 'starts_at' => $sF2->starts_at, 'ends_at' => $sF2->ends_at, 'status' => 'confirmed']);

        // Upcoming/past scope + sort order + teacher_id/program_id filters
        $this->api($learner, 'GET', '/api/v1/bookings?scope=past')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $bPast->id);
        $this->api($learner, 'GET', '/api/v1/bookings?scope=upcoming&sort=desc')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $bF2->id);
        $this->api($learner, 'GET', "/api/v1/bookings?teacher_id={$t1->id}&scope=upcoming")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $bF1->id);
        $this->api($learner, 'GET', "/api/v1/bookings?program_id={$p2->id}")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $bF2->id);

        // Teacher cannot bypass scoping by passing another teacher_id filter
        $this->api($t1, 'GET', "/api/v1/bookings?teacher_id={$t2->id}")->assertOk()->assertJsonPath('meta.total', 0);

        // Optional timezone adds local display fields while keeping starts_at strictly UTC
        $bookingRow = $this->api($learner, 'GET', "/api/v1/bookings?program_id={$p1->id}&scope=upcoming&timezone=Africa/Cairo")
            ->assertOk()
            ->json('data.0');
        $this->assertStringEndsWith('+00:00', $bookingRow['starts_at']);
        $this->assertSame('Africa/Cairo', $bookingRow['display_timezone']);
        $this->assertArrayHasKey('starts_at_local', $bookingRow);
        $this->assertArrayHasKey('ends_at_local', $bookingRow);

        // Available slots and teacher availability support timezone local display too
        $from = urlencode(now()->utc()->addHour()->toIso8601String());
        $to = urlencode(now()->utc()->addDays(6)->toIso8601String());
        $availRow = $this->api($learner, 'GET', "/api/v1/booking/available-slots?from={$from}&to={$to}&program_id={$p1->id}&teacher_id={$t1->id}&timezone=Europe/Berlin")
            ->assertOk()
            ->json('data.0');
        $this->assertSame('Europe/Berlin', $availRow['display_timezone']);
        $this->assertStringEndsWith('+00:00', $availRow['starts_at']);
        $this->assertArrayHasKey('starts_at_local', $availRow);

        $teacherRow = $this->api($t1, 'GET', '/api/v1/teacher/availability?timezone=Africa/Cairo')
            ->assertOk()
            ->json('data.0');
        $this->assertSame('Africa/Cairo', $teacherRow['display_timezone']);
        $this->assertArrayHasKey('starts_at_local', $teacherRow);

        // Invalid timezone rejected cleanly with 422
        $this->api($learner, 'GET', '/api/v1/bookings?timezone=Invalid/Zone')->assertUnprocessable()->assertJsonPath('reason', 'booking_invalid_timezone');
        $this->api($t1, 'GET', '/api/v1/teacher/availability?timezone=Invalid/Zone')->assertUnprocessable()->assertJsonPath('reason', 'booking_invalid_timezone');
    }

    public function test_cutoff_windows_enforce_non_admin_limits_and_record_cancelled_by_role(): void
    {
        config()->set('booking.cancellation_cutoff_minutes', 120);
        config()->set('booking.reschedule_cutoff_minutes', 180);

        $prog = $this->makeProgram('w3-cut');
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $soon = now()->utc()->addMinutes(60);
        $later = now()->utc()->addDays(2)->startOfHour();

        $sSoon = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $soon, 'ends_at' => $soon->copy()->addMinutes(45), 'status' => 'reserved']);
        $sLater = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $later, 'ends_at' => $later->copy()->addMinutes(45), 'status' => 'open']);
        $sTeacherCancel = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $later->copy()->addHours(3), 'ends_at' => $later->copy()->addHours(3)->addMinutes(45), 'status' => 'reserved']);

        $sub = Subscription::query()->create([
            'learner_id' => $learner->id,
            'program_id' => $prog->id,
            'plan_code' => 'eg-8',
            'status' => SubscriptionState::Active->value,
            'credits_remaining' => 1,
            'currency_code' => 'EGP',
        ]);

        $bSoon = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $sSoon->id, 'program_id' => $prog->id, 'subscription_id' => $sub->id, 'starts_at' => $sSoon->starts_at, 'ends_at' => $sSoon->ends_at, 'status' => 'confirmed']);
        $bTeacher = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $sTeacherCancel->id, 'program_id' => $prog->id, 'subscription_id' => $sub->id, 'starts_at' => $sTeacherCancel->starts_at, 'ends_at' => $sTeacherCancel->ends_at, 'status' => 'confirmed']);

        // Learner blocked inside cutoff windows with localized AR/EN errors
        $this->api($learner, 'POST', "/api/v1/bookings/{$bSoon->id}/cancel", [], 'ar')
            ->assertConflict()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('reason', 'booking_cancellation_cutoff');
        $this->api($learner, 'POST', "/api/v1/bookings/{$bSoon->id}/reschedule", ['slot_id' => $sLater->id], 'en')
            ->assertConflict()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('reason', 'booking_reschedule_cutoff');

        // Admin can override cancellation cutoff and audit records cancelled_by_role=admin
        $this->api($admin, 'POST', "/api/v1/bookings/{$bSoon->id}/cancel", ['reason' => 'emergency'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(2, $sub->fresh()->credits_remaining);
        $adminAudit = AuditEvent::query()->where('subject_type', 'booking')->where('subject_id', (string) $bSoon->id)->where('action', 'booking.cancelled')->latest('id')->firstOrFail();
        $this->assertSame('admin', $adminAudit->metadata['cancelled_by_role'] ?? null);

        // Teacher cancellation outside cutoff restores credit and records cancelled_by_role=teacher
        $this->api($teacher, 'POST', "/api/v1/bookings/{$bTeacher->id}/cancel", ['reason' => 'teacher unavailable'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(3, $sub->fresh()->credits_remaining);
        $teacherAudit = AuditEvent::query()->where('subject_type', 'booking')->where('subject_id', (string) $bTeacher->id)->where('action', 'booking.cancelled')->latest('id')->firstOrFail();
        $this->assertSame('teacher', $teacherAudit->metadata['cancelled_by_role'] ?? null);
    }
}
