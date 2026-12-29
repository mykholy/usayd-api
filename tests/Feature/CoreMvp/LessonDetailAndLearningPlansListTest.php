<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\LearningPlan;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Infrastructure\Models\LessonAttendance;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class LessonDetailAndLearningPlansListTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test-0190', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, [], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
        ]);
    }

    private function makeProgram(): Program
    {
        return Program::query()->create([
            'slug' => 'lesson-detail-p',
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

    public function test_get_lesson_detail_enforces_rbac_draft_privacy_and_never_issues_jwt(): void
    {
        $prog = $this->makeProgram();
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $liveStart = now()->utc()->subMinutes(5);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $prog->id, 'starts_at' => $liveStart, 'ends_at' => $liveStart->copy()->addMinutes(45), 'status' => 'reserved']);
        $booking = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $slot->id, 'program_id' => $prog->id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'status' => 'confirmed']);

        $futureStart = now()->utc()->addHours(4);
        $futureSlot = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $prog->id, 'starts_at' => $futureStart, 'ends_at' => $futureStart->copy()->addMinutes(45), 'status' => 'reserved']);
        $futureBooking = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $futureSlot->id, 'program_id' => $prog->id, 'starts_at' => $futureSlot->starts_at, 'ends_at' => $futureSlot->ends_at, 'status' => 'confirmed']);

        // Unauthenticated -> 401; malformed/missing -> 404; unrelated users -> 403
        $this->getJson("/api/v1/lessons/{$booking->id}")->assertUnauthorized();
        $this->api($l1, 'GET', '/api/v1/lessons/not-a-number')->assertNotFound();
        $this->api($l1, 'GET', '/api/v1/lessons/999999')->assertNotFound();
        $this->api($l2, 'GET', "/api/v1/lessons/{$booking->id}")->assertForbidden();
        $this->api($t2, 'GET', "/api/v1/lessons/{$booking->id}")->assertForbidden();

        // Future lesson shows attendance_state=pending, can_join=false, window_status=not_open
        $this->api($l1, 'GET', "/api/v1/lessons/{$futureBooking->id}")
            ->assertOk()
            ->assertJsonPath('data.attendance_state', 'pending')
            ->assertJsonPath('data.can_join', false)
            ->assertJsonPath('data.window_status', 'not_open');

        LessonAttendance::query()->create([
            'booking_id' => $booking->id,
            'teacher_id' => $t1->id,
            'learner_id' => $l1->id,
            'status' => 'present',
            'marked_by' => $t1->id,
            'marked_at' => now()->utc(),
        ]);
        $report = LessonReport::query()->create([
            'booking_id' => $booking->id,
            'teacher_id' => $t1->id,
            'learner_id' => $l1->id,
            'summary' => 'Draft summary',
            'attendance_status' => 'present',
            'status' => 'draft',
            'revision' => 1,
        ]);

        // Learner sees lesson status, attendance_state=verified, can_join=true, recording_enabled=false, NO livekit JWT, and draft report hidden (null)
        $learnerData = $this->api($l1, 'GET', "/api/v1/lessons/{$booking->id}", 'ar')
            ->assertOk()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.booking_id', $booking->id)
            ->assertJsonPath('data.teacher_id', $t1->id)
            ->assertJsonPath('data.learner_id', $l1->id)
            ->assertJsonPath('data.attendance_state', 'verified')
            ->assertJsonPath('data.can_join', true)
            ->assertJsonPath('data.window_status', 'open')
            ->assertJsonPath('data.recording_enabled', false)
            ->assertJsonPath('data.attendance.status', 'present')
            ->assertJsonPath('data.report', null)
            ->json('data');
        $this->assertArrayNotHasKey('livekit', $learnerData);
        $this->assertArrayNotHasKey('token', $learnerData);
        $this->assertArrayNotHasKey('email', $learnerData['teacher']);
        $this->assertArrayNotHasKey('email', $learnerData['learner']);

        // Teacher and admin see draft report metadata
        $this->api($t1, 'GET', "/api/v1/lessons/{$booking->id}")->assertOk()->assertJsonPath('data.report.status', 'draft')->assertJsonPath('data.report.revision', 1);
        $this->api($admin, 'GET', "/api/v1/lessons/{$booking->id}")->assertOk()->assertJsonPath('data.report.status', 'draft');

        // Once published, learner sees published report summary
        $report->update(['status' => 'published', 'published_at' => now()->utc()]);
        $this->api($l1, 'GET', "/api/v1/lessons/{$booking->id}")->assertOk()->assertJsonPath('data.report.status', 'published');
    }

    public function test_get_learning_plans_list_enforces_role_scoping_and_filters(): void
    {
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $academic = User::factory()->create(['role' => 'academic', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $support = User::factory()->create(['role' => 'support', 'status' => 'active']);
        $finance = User::factory()->create(['role' => 'finance', 'status' => 'active']);

        $p1 = LearningPlan::query()->create(['user_id' => $l1->id, 'teacher_id' => $t1->id, 'title' => 'Juz Amma', 'status' => 'active', 'curriculum_level' => 'beginner']);
        $p2 = LearningPlan::query()->create(['user_id' => $l2->id, 'teacher_id' => $t2->id, 'title' => 'Tajweed', 'status' => 'completed', 'curriculum_level' => 'intermediate']);

        // Unauthenticated -> 401; support/finance -> 403
        $this->getJson('/api/v1/learning-plans')->assertUnauthorized();
        $this->api($support, 'GET', '/api/v1/learning-plans')->assertForbidden();
        $this->api($finance, 'GET', '/api/v1/learning-plans')->assertForbidden();

        // Validation errors localized in AR & EN
        $this->api($l1, 'GET', '/api/v1/learning-plans?status=invalid', 'ar')->assertUnprocessable()->assertHeader('Content-Language', 'ar');
        $this->api($l1, 'GET', '/api/v1/learning-plans?per_page=100', 'en')->assertUnprocessable()->assertHeader('Content-Language', 'en');

        // Learner sees only own plans (cannot widen via user_id query param)
        $this->api($l1, 'GET', "/api/v1/learning-plans?user_id={$l2->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $p1->id);

        // Teacher sees only assigned learners' plans
        $this->api($t1, 'GET', "/api/v1/learning-plans?teacher_id={$t2->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $p1->id);

        // Academic & Admin see all and can filter by status/user_id/teacher_id
        $this->api($academic, 'GET', '/api/v1/learning-plans')->assertOk()->assertJsonPath('meta.total', 2);
        $this->api($admin, 'GET', "/api/v1/learning-plans?status=completed&user_id={$l2->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $p2->id);
    }
}
