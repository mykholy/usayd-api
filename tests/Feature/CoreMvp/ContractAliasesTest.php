<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\InAppNotification;
use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ContractAliasesTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $h = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($idem !== null) {
            $h['Idempotency-Key'] = $idem;
        }

        return $this->json($method, $uri, $data, $h);
    }

    public function test_teacher_me_availability_alias_and_overlap_guard(): void
    {
        $p = Program::query()->create(['slug' => 'alias-p', 'title_ar' => 'ب', 'title_en' => 'P', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $t = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $l = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $s1 = now()->utc()->addDays(2)->startOfHour();
        $s2 = $s1->copy()->addHours(2);
        $payload = ['slots' => [
            ['starts_at' => $s1->toIso8601String(), 'ends_at' => $s1->copy()->addMinutes(45)->toIso8601String(), 'program_id' => $p->id],
            ['starts_at' => $s2->toIso8601String(), 'ends_at' => $s2->copy()->addMinutes(45)->toIso8601String(), 'program_id' => $p->id],
        ]];

        $this->api($l, 'PUT', '/api/v1/teachers/me/availability', $payload)->assertForbidden();
        $this->api($t, 'PUT', '/api/v1/teachers/me/availability', $payload, 'alias-av-1')->assertOk()->assertJsonCount(2, 'data');
        $this->api($t, 'PUT', '/api/v1/teachers/me/availability', $payload, 'alias-av-2')->assertConflict();
    }

    public function test_bulk_notifications_read_alias_enforces_user_isolation(): void
    {
        $u1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $u2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $n1 = InAppNotification::query()->create(['user_id' => $u1->id, 'type' => 'lesson_reminder', 'title_ar' => 'ت', 'title_en' => 'R', 'body_ar' => 'ب', 'body_en' => 'B']);
        $n2 = InAppNotification::query()->create(['user_id' => $u1->id, 'type' => 'lesson_reminder', 'title_ar' => 'ت', 'title_en' => 'R', 'body_ar' => 'ب', 'body_en' => 'B']);
        InAppNotification::query()->create(['user_id' => $u2->id, 'type' => 'lesson_reminder', 'title_ar' => 'ت', 'title_en' => 'R', 'body_ar' => 'ب', 'body_en' => 'B']);

        // Passing u1's ID as u2 marks 0 rows and leaves u1 unread intact.
        $this->api($u2, 'POST', '/api/v1/me/notifications/read', ['ids' => [$n1->id]])->assertOk()->assertJsonPath('data.marked_count', 0)->assertJsonPath('data.unread_count', 1);
        $this->api($u1, 'POST', '/api/v1/me/notifications/read', ['ids' => [$n1->id]])->assertOk()->assertJsonPath('data.marked_count', 1)->assertJsonPath('data.unread_count', 1);
        $this->api($u1, 'POST', '/api/v1/me/notifications/read', [])->assertOk()->assertJsonPath('data.marked_count', 1)->assertJsonPath('data.unread_count', 0);
        $this->assertNotNull($n2->fresh()->read_at);
    }
}
