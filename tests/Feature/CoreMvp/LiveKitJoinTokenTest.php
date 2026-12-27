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

final class LiveKitJoinTokenTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, $data, array_merge(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'], $extraHeaders));
    }

    public function test_join_emits_hs256_livekit_token_with_recording_disabled_and_enforces_rbac(): void
    {
        config([
            'livekit.url' => 'wss://livekit.test.invalid',
            'livekit.api_key' => 'lk_test_key',
            'livekit.api_secret' => 'lk_test_secret_value',
            'livekit.token_ttl_seconds' => 1800,
        ]);

        $program = Program::query()->create(['slug' => 'lk-prog', 'title_ar' => 'ب', 'title_en' => 'P', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $start = now()->utc()->addMinutes(5);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $booking = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'confirmed']);

        $this->api($other, 'POST', "/api/v1/lessons/{$booking->id}/join")->assertForbidden();

        $res = $this->api($learner, 'POST', "/api/v1/lessons/{$booking->id}/join", [], ['Idempotency-Key' => 'lk-join-idem-test'])
            ->assertOk()
            ->assertJsonPath('data.can_join', true)
            ->assertJsonPath('data.livekit.url', 'wss://livekit.test.invalid')
            ->assertJsonPath('data.livekit.room', "usayd-lesson-{$booking->id}")
            ->assertJsonPath('data.livekit.recording_enabled', false);

        $this->assertDatabaseMissing('idempotency_keys', ['key' => 'lk-join-idem-test']);

        $jwt = (string) $res->json('data.livekit.token');
        [$h, $p, $s] = explode('.', $jwt);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$h}.{$p}", 'lk_test_secret_value', true)), '+/', '-_'), '=');
        $this->assertTrue(hash_equals($expected, $s));

        $claims = json_decode((string) base64_decode(strtr($p, '-_', '+/'), true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('lk_test_key', $claims['iss']);
        $this->assertSame((string) $learner->id, $claims['sub']);
        $this->assertTrue($claims['video']['roomJoin']);
        $this->assertFalse($claims['video']['roomRecord']);
    }
}
