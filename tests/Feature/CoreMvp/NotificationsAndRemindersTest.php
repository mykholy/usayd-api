<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\InAppNotification;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class NotificationsAndRemindersTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json($method, $uri, [], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    public function test_reminder_command_is_idempotent_and_notifications_are_user_scoped(): void
    {
        $program = Program::query()->create(['slug' => 'rem-prog', 'title_ar' => 'ب', 'title_en' => 'P', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'learner', 'status' => 'active']);

        $start = now()->utc()->addMinutes(30);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $program->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'confirmed']);

        Artisan::call('usayd:send-lesson-reminders', ['--minutes' => 60]);
        $this->assertSame(2, InAppNotification::query()->count());

        // Re-running must create zero duplicates
        Artisan::call('usayd:send-lesson-reminders', ['--minutes' => 60]);
        $this->assertSame(2, InAppNotification::query()->count());

        $nId = $this->api($learner, 'GET', '/api/v1/me/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.unread_count', 1)
            ->json('data.0.id');

        $this->api($other, 'GET', '/api/v1/me/notifications')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($other, 'POST', "/api/v1/me/notifications/{$nId}/read")->assertForbidden();
        $this->api($learner, 'POST', "/api/v1/me/notifications/{$nId}/read")->assertOk();
        $this->api($learner, 'GET', '/api/v1/me/notifications')->assertOk()->assertJsonPath('meta.unread_count', 0);
    }
}
