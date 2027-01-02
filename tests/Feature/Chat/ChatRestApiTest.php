<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ChatRestApiTest extends TestCase
{
    use RefreshDatabase;

    private int $slotOffset = 0;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Accept-Language' => $locale];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function seedBooking(User $learner, User $teacher, string $status = 'confirmed'): Booking
    {
        $starts = now()->utc()->addDay()->startOfHour()->addHours($this->slotOffset++);
        $ends = $starts->copy()->addMinutes(45);
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'starts_at' => $starts, 'ends_at' => $ends, 'status' => 'booked']);

        return Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'starts_at' => $starts, 'ends_at' => $ends, 'status' => $status]);
    }

    public function test_chat_rest_endpoints_rbac_localization_and_zero_pii(): void
    {
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active', 'name' => 'Adult Learner', 'email' => 'l@example.invalid', 'phone' => '+201000000010']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'name' => 'Sheikh Teacher', 'email' => 't@example.invalid', 'phone' => '+201000000020']);
        $outsider = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $booking = $this->seedBooking($learner, $teacher);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/conversations')->assertUnauthorized();

        // Disabled by default -> 403 localized AR/EN
        config(['chat.enabled' => false]);
        $this->api($learner, 'GET', '/api/v1/conversations', [], null, 'en')->assertForbidden();
        $arDisabled = $this->api($learner, 'GET', '/api/v1/conversations', [], null, 'ar')->assertForbidden();
        $this->assertStringContainsString('المحادثة التعليمية', (string) $arDisabled->json('detail'));

        config(['chat.enabled' => true, 'chat.minors_enabled' => false]);

        // Outsider denied provisioning -> 403
        $this->api($outsider, 'POST', '/api/v1/conversations', ['assignment_id' => $booking->id], 'conv-out')->assertForbidden();

        // Provision idempotently; zero PII
        $convRes = $this->api($learner, 'POST', '/api/v1/conversations', ['assignment_id' => $booking->id], 'conv-1')->assertCreated();
        $convId = $convRes->json('data.id');
        $rawConv = (string) $convRes->getContent();
        $this->assertStringNotContainsString('l@example.invalid', $rawConv);
        $this->assertStringNotContainsString('t@example.invalid', $rawConv);
        $this->assertStringNotContainsString('+201000000010', $rawConv);
        $this->assertStringNotContainsString('+201000000020', $rawConv);

        $this->api($teacher, 'POST', '/api/v1/conversations', ['assignment_id' => $booking->id], 'conv-2')->assertOk()->assertJsonPath('data.id', $convId);

        // Outsider cannot read messages, send, update prefs, or report
        $this->api($outsider, 'GET', "/api/v1/conversations/{$convId}/messages")->assertForbidden();
        $this->api($outsider, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-out', 'type' => 'text', 'body' => 'nope'], 'm-out')->assertForbidden();
        $this->api($outsider, 'PATCH', "/api/v1/conversations/{$convId}/preferences", ['pinned' => true])->assertForbidden();

        // Non-integer payload ID rejected strictly by FormRequest -> 422
        $this->api($teacher, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-bad', 'type' => 'homework', 'payload' => ['task_id' => 'abc']], 'm-bad')->assertUnprocessable();

        // Send text + ayah_ref + idempotent replay + cursor conflict
        $msgId = $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-1', 'type' => 'text', 'body' => 'Salaam'], 'm-1')
            ->assertCreated()->assertJsonPath('data.seq', 1)->json('data.id');
        $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-1', 'type' => 'text', 'body' => 'Salaam'], 'm-1-replay')
            ->assertOk()->assertJsonPath('data.id', $msgId);
        $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-1', 'type' => 'text', 'body' => 'Tampered'], 'm-1-bad')
            ->assertConflict();

        $this->api($teacher, 'POST', "/api/v1/conversations/{$convId}/messages", ['client_id' => 'c-2', 'type' => 'ayah_ref', 'payload' => ['surah' => 1, 'from_ayah' => 1, 'to_ayah' => 7], 'reply_to_id' => $msgId], 'm-2')
            ->assertCreated()->assertJsonPath('data.seq', 2);

        $this->api($learner, 'GET', "/api/v1/conversations/{$convId}/messages?before_seq=2&after_seq=1")->assertUnprocessable();
        $this->api($learner, 'GET', "/api/v1/conversations/{$convId}/messages?after_seq=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.seq', 2);

        // Update preferences (monotonic read cursor) & report message
        $this->api($learner, 'PATCH', "/api/v1/conversations/{$convId}/preferences", ['pinned' => true, 'last_read_seq' => 50])
            ->assertOk()->assertJsonPath('data.pinned', true)->assertJsonPath('data.last_read_seq', 2)->assertJsonPath('data.unread_count', 0);
        $this->api($learner, 'GET', '/api/v1/conversations?filter=pinned&search=Sheikh')->assertOk()->assertJsonCount(1, 'data');

        $this->api($outsider, 'POST', "/api/v1/messages/{$msgId}/report", ['reason' => 'spam'])->assertForbidden();
        $this->api($teacher, 'POST', "/api/v1/messages/{$msgId}/report", ['reason' => 'contact_sharing', 'detail' => 'Check'])->assertCreated()->assertJsonPath('data.status', 'open');
        $this->api($teacher, 'POST', "/api/v1/messages/{$msgId}/report", ['reason' => 'spam'])->assertConflict();
    }
}
