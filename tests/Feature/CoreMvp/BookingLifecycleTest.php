<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class BookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idemKey = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function makeProgram(): Program
    {
        return Program::query()->create(['slug' => 'quran-test', 'title_ar' => 'برنامج', 'title_en' => 'Program', 'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Description', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
    }

    public function test_cancel_releases_slot_allows_rebooking_and_enforces_rbac(): void
    {
        $program = $this->makeProgram();
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(3)->startOfHour();
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'open']);

        $bookingId = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id], 'book-l1')->assertCreated()->json('data.id');
        $this->api($l2, 'POST', "/api/v1/bookings/{$bookingId}/cancel")->assertForbidden();
        $this->api($l1, 'POST', "/api/v1/bookings/{$bookingId}/cancel", ['reason' => 'schedule'], 'cancel-l1')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api($l1, 'POST', "/api/v1/bookings/{$bookingId}/cancel", ['reason' => 'schedule'], 'cancel-l1')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api($l1, 'POST', "/api/v1/bookings/{$bookingId}/cancel")->assertConflict();
        $this->assertSame('open', $slot->fresh()->status);
        $this->api($l2, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id], 'book-l2')->assertCreated()->assertJsonPath('data.slot_id', $slot->id);
    }

    public function test_reschedule_swaps_slots_atomically_and_rejects_conflicts(): void
    {
        $program = $this->makeProgram();
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $base = now()->utc()->addDays(4)->startOfHour();
        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $s3 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $base->copy()->addHours(4), 'ends_at' => $base->copy()->addHours(4)->addMinutes(45), 'status' => 'open']);

        $b1 = $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $s1->id])->assertCreated()->json('data.id');
        $this->api($l2, 'POST', '/api/v1/bookings', ['slot_id' => $s3->id])->assertCreated();
        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $s1->id])->assertConflict();
        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $s3->id])->assertConflict();
        $this->api($l2, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $s2->id])->assertForbidden();
        $this->api($l1, 'POST', "/api/v1/bookings/{$b1}/reschedule", ['slot_id' => $s2->id], 'resched-1')->assertOk()->assertJsonPath('data.slot_id', $s2->id);
        $this->assertSame('open', $s1->fresh()->status);
        $this->assertSame('reserved', $s2->fresh()->status);
    }
}
