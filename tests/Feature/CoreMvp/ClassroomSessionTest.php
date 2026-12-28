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

final class ClassroomSessionTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, $data, array_merge([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ], $extraHeaders));
    }

    /** @return array{teacher: User, learner: User, otherLearner: User, booking: Booking} */
    private function seedLesson(int $startOffsetMinutes = -5, string $status = 'confirmed'): array
    {
        $program = Program::query()->firstOrCreate(
            ['slug' => 'classroom-session'],
            [
                'title_ar' => 'برنامج', 'title_en' => 'Program',
                'summary_ar' => 'ملخص', 'summary_en' => 'Summary',
                'description_ar' => 'وصف', 'description_en' => 'Description',
                'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true,
            ],
        );
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $otherLearner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addMinutes($startOffsetMinutes);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $booking = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => $status]);

        return compact('teacher', 'learner', 'otherLearner', 'booking');
    }

    public function test_join_leave_participants_and_recording_always_off(): void
    {
        config([
            'livekit.url' => 'wss://livekit.test.invalid',
            'livekit.api_key' => 'lk_test_key',
            'livekit.api_secret' => 'lk_test_secret_value',
            'livekit.token_ttl_seconds' => 99999,
        ]);
        $fx = $this->seedLesson();
        $id = $fx['booking']->id;

        $this->api($fx['otherLearner'], 'GET', "/api/v1/lessons/{$id}/participants")->assertForbidden();
        $this->api($fx['otherLearner'], 'POST', "/api/v1/lessons/{$id}/leave")->assertForbidden();

        $joinRes = $this->api($fx['learner'], 'POST', "/api/v1/lessons/{$id}/join", [], ['Idempotency-Key' => 'cls-join-1'])
            ->assertOk()
            ->assertJsonPath('data.recording_enabled', false)
            ->assertJsonPath('data.provider_status', 'ready')
            ->assertJsonPath('data.livekit.recording_enabled', false);

        [, $payload] = explode('.', (string) $joinRes->json('data.livekit.token'));
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($claims['video']['roomRecord']);
        $this->assertLessThanOrEqual(3600, $claims['exp'] - ($claims['nbf'] + 5));
        $this->assertDatabaseMissing('idempotency_keys', ['key' => 'cls-join-1']);

        $json = (string) $this->api($fx['teacher'], 'GET', "/api/v1/lessons/{$id}/participants")
            ->assertOk()->assertJsonPath('data.recording_enabled', false)->getContent();
        $this->assertStringNotContainsString($fx['learner']->email, $json);

        $this->travel(120)->seconds();
        $leave = $this->api($fx['learner'], 'POST', "/api/v1/lessons/{$id}/leave")->assertOk();
        $this->assertGreaterThan(0, (int) $leave->json('data.coverage_seconds'));
    }

    public function test_join_unavailable_and_localized_conflicts(): void
    {
        config(['livekit.url' => '', 'livekit.api_key' => '', 'livekit.api_secret' => '']);
        $fx = $this->seedLesson(startOffsetMinutes: -2);
        $res = $this->api($fx['learner'], 'POST', "/api/v1/lessons/{$fx['booking']->id}/join")
            ->assertOk()->assertJsonPath('data.provider_status', 'unavailable')->assertJsonPath('data.recording_enabled', false);
        $this->assertNull($res->json('data.livekit'));

        $future = $this->seedLesson(startOffsetMinutes: 120);
        $ar = $this->api($future['learner'], 'POST', "/api/v1/lessons/{$future['booking']->id}/join", [], ['Accept-Language' => 'ar'])
            ->assertConflict()->assertJsonPath('code', 'JOIN_WINDOW_NOT_OPEN');
        $this->assertStringContainsString('نافذة الدخول', (string) $ar->json('detail'));

        $en = $this->api($future['learner'], 'POST', "/api/v1/lessons/{$future['booking']->id}/join", [], ['Accept-Language' => 'en'])
            ->assertConflict()->assertJsonPath('code', 'JOIN_WINDOW_NOT_OPEN');
        $this->assertStringContainsString('join window', strtolower((string) $en->json('detail')));

        $cancelled = $this->seedLesson(startOffsetMinutes: 0, status: 'cancelled');
        $this->api($cancelled['learner'], 'POST', "/api/v1/lessons/{$cancelled['booking']->id}/join")
            ->assertConflict()->assertJsonPath('code', 'BOOKING_CANCELLED');
    }
}
