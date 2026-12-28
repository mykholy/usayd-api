<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TeacherAvailabilityHardeningTest extends TestCase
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

    private function makeProgram(string $slug = 'avail-h'): Program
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

    public function test_teacher_availability_duration_dst_active_teacher_and_history_delete_guard(): void
    {
        $prog = $this->makeProgram();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $base = now()->utc()->addDays(2)->startOfHour();

        // Admin cannot create availability for a learner user.
        $this->api($admin, 'POST', '/api/v1/teacher/availability', [
            'teacher_id' => $learner->id,
            'starts_at' => $base->toIso8601String(),
            'ends_at' => $base->copy()->addMinutes(45)->toIso8601String(),
        ])->assertUnprocessable();

        // Duration bounds enforced (too short: 5 min, too long: 9 hours).
        $this->api($teacher, 'POST', '/api/v1/teacher/availability', [
            'starts_at' => $base->toIso8601String(),
            'ends_at' => $base->copy()->addMinutes(5)->toIso8601String(),
        ])->assertUnprocessable();
        $this->api($teacher, 'POST', '/api/v1/teacher/availability', [
            'starts_at' => $base->toIso8601String(),
            'ends_at' => $base->copy()->addHours(9)->toIso8601String(),
        ])->assertUnprocessable();

        // DST spring-forward gap rejected with 422 dst_gap instead of shifting.
        $this->api($teacher, 'POST', '/api/v1/teacher/availability', [
            'starts_at' => '2027-03-28T02:30:00',
            'ends_at' => '2027-03-28T03:15:00',
            'timezone' => 'Europe/Berlin',
        ])->assertUnprocessable()->assertJsonPath('reason', 'dst_gap');

        // DST fall-back ambiguous local time requires dst_resolution and returns offered offsets.
        $this->api($teacher, 'POST', '/api/v1/teacher/availability', [
            'starts_at' => '2027-10-31T02:30:00',
            'ends_at' => '2027-10-31T03:15:00',
            'timezone' => 'Europe/Berlin',
        ])->assertUnprocessable()
            ->assertJsonPath('reason', 'dst_ambiguous_needs_resolution')
            ->assertJsonPath('offered_offsets', ['+02:00', '+01:00']);

        // Batch replaceOrAdd rolls back completely if the second slot overlaps.
        $existing = $this->api($teacher, 'POST', '/api/v1/teacher/availability', [
            'starts_at' => $base->toIso8601String(),
            'ends_at' => $base->copy()->addMinutes(45)->toIso8601String(),
            'program_id' => $prog->id,
        ])->assertCreated()->json('data.id');

        $nonOverlapping = $base->copy()->addHours(3);
        $this->api($teacher, 'PUT', '/api/v1/teachers/me/availability', [
            'slots' => [
                ['starts_at' => $nonOverlapping->toIso8601String(), 'ends_at' => $nonOverlapping->copy()->addMinutes(45)->toIso8601String()],
                ['starts_at' => $base->copy()->addMinutes(15)->toIso8601String(), 'ends_at' => $base->copy()->addMinutes(60)->toIso8601String()],
            ],
        ])->assertConflict()->assertJsonPath('reason', 'availability_slot_overlap');
        $this->assertSame(1, AvailabilitySlot::query()->where('teacher_id', $teacher->id)->count());

        // Deleting a slot that has a cancelled booking returns 409 (not FK 1451 HTTP 500).
        $bookingId = $this->api($learner, 'POST', '/api/v1/bookings', ['slot_id' => $existing])->assertCreated()->json('data.id');
        $this->api($learner, 'POST', "/api/v1/bookings/{$bookingId}/cancel")->assertOk();
        $this->api($teacher, 'DELETE', "/api/v1/teacher/availability/{$existing}")
            ->assertConflict()
            ->assertJsonPath('reason', 'availability_slot_has_history');
    }
}
