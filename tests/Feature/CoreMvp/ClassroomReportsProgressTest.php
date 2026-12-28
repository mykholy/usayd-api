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

final class ClassroomReportsProgressTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, $data, array_merge([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ], $extraHeaders));
    }

    public function test_report_draft_evaluation_optimistic_concurrency_publish_and_progress(): void
    {
        $program = Program::query()->create([
            'slug' => 'classroom-reports', 'title_ar' => 'برنامج', 'title_en' => 'Program',
            'summary_ar' => 'ملخص', 'summary_en' => 'Summary',
            'description_ar' => 'وصف', 'description_en' => 'Description',
            'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true,
        ]);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $otherTeacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $otherLearner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $start = now()->utc()->subMinutes(10);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $booking = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'confirmed']);
        $id = $booking->id;

        $this->api($teacher, 'PUT', "/api/v1/lessons/{$id}/report-draft", [
            'summary' => 'Attempt', 'attendance_status' => 'present', 'status' => 'published',
            'evaluation' => ['memorization' => 9],
        ])->assertUnprocessable();

        $draft = $this->api($teacher, 'PUT', "/api/v1/lessons/{$id}/report-draft", [
            'summary' => 'Initial draft', 'strengths' => 'Steady pacing', 'next_steps' => 'Review 1-5',
            'homework' => 'Practice daily', 'attendance_status' => 'present', 'status' => 'published',
            'expected_revision' => 0,
            'evaluation' => [
                'memorization' => 4, 'tajweed' => 3, 'fluency' => 5, 'participation' => 4,
                'passages' => [['label' => 'Surah Al-Fatihah 1-7', 'rating' => 'good']],
            ],
        ], ['Idempotency-Key' => 'draft-save-b1'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.evaluation.memorization', 4);

        $this->api($learner, 'GET', "/api/v1/lessons/{$id}/report")->assertNotFound();
        $this->api($learner, 'GET', '/api/v1/me/progress')
            ->assertOk()
            ->assertJsonPath('data.totals.published_reports_count', 0)
            ->assertJsonPath('data.evaluation_averages.memorization', null);

        $this->api($teacher, 'POST', "/api/v1/lessons/{$id}/report", [
            'summary' => 'Stale', 'attendance_status' => 'present', 'status' => 'draft', 'expected_revision' => 0,
        ])->assertConflict()->assertJsonPath('code', 'REPORT_STALE_REVISION')->assertJsonPath('current_revision', 1);

        $this->api($teacher, 'POST', "/api/v1/lessons/{$id}/report", [
            'summary' => 'Final published', 'strengths' => 'Clear', 'next_steps' => 'Next page',
            'homework' => 'Recite 3x', 'attendance_status' => 'present', 'status' => 'published',
            'expected_revision' => (int) $draft->json('data.revision'),
            'evaluation' => [
                'memorization' => 5, 'tajweed' => 4, 'fluency' => 4, 'participation' => 5,
                'passages' => [['label' => 'Surah Al-Fatihah 1-7', 'rating' => 'excellent']],
            ],
        ])->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.revision', 2);

        $this->api($teacher, 'POST', "/api/v1/lessons/{$id}/report", [
            'summary' => 'Overwrite', 'attendance_status' => 'present', 'status' => 'draft',
        ])->assertConflict()->assertJsonPath('code', 'REPORT_ALREADY_PUBLISHED');

        $this->api($teacher, 'POST', "/api/v1/lessons/{$id}/attendance", [
            'status' => 'present', 'notes' => 'On time',
        ], ['Idempotency-Key' => 'att-cls-b1'])->assertCreated();

        $this->api($learner, 'GET', "/api/v1/lessons/{$id}/report")
            ->assertOk()->assertJsonPath('data.evaluation.tajweed', 4);
        $this->api($otherLearner, 'GET', "/api/v1/lessons/{$id}/report")->assertForbidden();
        $this->api($otherLearner, 'GET', "/api/v1/learners/{$learner->id}/progress")->assertForbidden();
        $this->api($otherTeacher, 'GET', "/api/v1/learners/{$learner->id}/progress")->assertForbidden();

        $this->api($learner, 'GET', '/api/v1/me/progress')
            ->assertOk()
            ->assertJsonPath('data.totals.lessons_recorded', 1)
            ->assertJsonPath('data.totals.attendance_rate', 100)
            ->assertJsonPath('data.totals.published_reports_count', 1)
            ->assertJsonPath('data.evaluation_averages.memorization', 5);

        $this->api($teacher, 'GET', "/api/v1/learners/{$learner->id}/progress")
            ->assertOk()->assertJsonPath('data.totals.published_reports_count', 1);
        $this->api($admin, 'GET', "/api/v1/learners/{$learner->id}/progress")
            ->assertOk()->assertJsonPath('data.totals.published_reports_count', 1);
    }
}
