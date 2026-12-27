<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AvailabilityAndAttendanceTest extends TestCase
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
        return Program::query()->create(['slug' => 'quran-aa', 'title_ar' => 'برنامج', 'title_en' => 'Program', 'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Description', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
    }

    public function test_teacher_availability_crud_overlap_and_rbac(): void
    {
        $program = $this->makeProgram();
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addDays(2)->startOfHour();
        $end = $start->copy()->addMinutes(45);

        $this->api($learner, 'GET', '/api/v1/teacher/availability')->assertForbidden();
        $slot = $this->api($t1, 'POST', '/api/v1/teacher/availability', ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'program_id' => $program->id], 'av-1')->assertCreated()->json('data');
        $this->api($t1, 'POST', '/api/v1/teacher/availability', ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'program_id' => $program->id], 'av-1')->assertCreated()->assertJsonPath('data.id', $slot['id']);
        $this->api($t1, 'POST', '/api/v1/teacher/availability', ['starts_at' => $start->copy()->addMinutes(15)->toIso8601String(), 'ends_at' => $end->copy()->addMinutes(15)->toIso8601String(), 'program_id' => $program->id])->assertConflict();
        $this->api($t2, 'GET', "/api/v1/teacher/availability?teacher_id={$t1->id}")->assertForbidden();
        $this->api($t2, 'DELETE', "/api/v1/teacher/availability/{$slot['id']}")->assertForbidden();
        $this->api($t1, 'GET', '/api/v1/teacher/availability')->assertOk()->assertJsonPath('meta.total', 1);
        $this->api($t1, 'DELETE', "/api/v1/teacher/availability/{$slot['id']}")->assertOk()->assertJsonPath('data.deleted', true);
    }

    public function test_attendance_records_and_completes_booking_with_rbac(): void
    {
        $program = $this->makeProgram();
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->subMinutes(10);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $b = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $slot->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'confirmed']);

        $this->api($t1, 'DELETE', "/api/v1/teacher/availability/{$slot->id}")->assertConflict();
        $this->api($l1, 'POST', "/api/v1/lessons/{$b->id}/attendance", ['status' => 'present'])->assertForbidden();
        $this->api($t2, 'POST', "/api/v1/lessons/{$b->id}/attendance", ['status' => 'present'])->assertForbidden();
        $this->api($l1, 'GET', "/api/v1/lessons/{$b->id}/attendance")->assertNotFound();
        $this->api($t1, 'POST', "/api/v1/lessons/{$b->id}/attendance", ['status' => 'present', 'notes' => 'On time'], 'att-1')->assertCreated()->assertJsonPath('data.status', 'present');
        $this->assertSame('completed', $b->fresh()->status);
        $this->api($l1, 'GET', "/api/v1/lessons/{$b->id}/attendance")->assertOk()->assertJsonPath('data.status', 'present');
        $this->api($l2, 'GET', "/api/v1/lessons/{$b->id}/attendance")->assertForbidden();
    }
}
