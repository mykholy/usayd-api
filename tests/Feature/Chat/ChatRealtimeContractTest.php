<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\OutboxMessage;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Chat\Domain\ChatSocketEventContract;
use App\Modules\Chat\Infrastructure\Services\ChatSocketAuthorizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ChatRealtimeContractTest extends TestCase
{
    use RefreshDatabase;

    private int $slotOffset = 0;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Accept-Language' => 'en'];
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

    public function test_socket_authorizer_enforces_flag_minor_gate_membership_and_revocation(): void
    {
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $outsider = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $minor = User::factory()->create(['role' => 'minor', 'status' => 'active']);
        $booking = $this->seedBooking($learner, $teacher);

        $authorizer = $this->app->make(ChatSocketAuthorizer::class);

        config(['chat.enabled' => false, 'chat.minors_enabled' => false]);
        $disabled = $authorizer->authorizeOperation($learner);
        $this->assertFalse($disabled['allowed']);
        $this->assertTrue($disabled['revoke']);
        $this->assertSame('chat_disabled', $disabled['reason']);

        config(['chat.enabled' => true, 'chat.minors_enabled' => false]);
        $convId = (int) $this->api($learner, 'POST', '/api/v1/conversations', ['assignment_id' => $booking->id], 'rt-conv-1')
            ->assertCreated()->json('data.id');

        $ok = $authorizer->authorizeOperation($learner, $convId);
        $this->assertTrue($ok['allowed']);
        $this->assertFalse($ok['revoke']);
        $this->assertSame('/chat', $ok['namespace']);
        $this->assertSame("conversation:{$convId}", $ok['room']);
        $this->assertTrue($ok['can_send']);

        $minorDenied = $authorizer->authorizeOperation($minor, $convId);
        $this->assertFalse($minorDenied['allowed']);
        $this->assertTrue($minorDenied['revoke']);
        $this->assertSame('chat_minors_disabled', $minorDenied['reason']);

        $outsiderDenied = $authorizer->authorizeOperation($outsider, $convId);
        $this->assertFalse($outsiderDenied['allowed']);
        $this->assertTrue($outsiderDenied['revoke']);
        $this->assertSame('chat_access_denied', $outsiderDenied['reason']);

        // Assignment revocation mid-session triggers deterministic socket revocation
        $booking->update(['status' => 'cancelled']);
        $revoked = $authorizer->authorizeOperation($learner, $convId);
        $this->assertFalse($revoked['allowed']);
        $this->assertTrue($revoked['revoke']);
        $this->assertSame('chat_assignment_inactive', $revoked['reason']);
    }

    public function test_outbox_emits_canonical_socket_event_and_enforces_idempotency_and_safety(): void
    {
        config(['chat.enabled' => true, 'chat.minors_enabled' => false]);

        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active', 'email' => 'secret-learner@example.invalid']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'email' => 'secret-teacher@example.invalid']);
        $booking = $this->seedBooking($learner, $teacher);

        $convId = (int) $this->api($learner, 'POST', '/api/v1/conversations', ['assignment_id' => $booking->id], 'rt-conv-2')
            ->assertCreated()->json('data.id');

        // Forged system message rejected
        $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", [
            'client_id' => 'sys-forge-1',
            'type' => 'system',
            'body' => 'Fake system notice',
        ], 'rt-sys-1')->assertUnprocessable();

        // Persist message and check canonical Socket.IO outbox payload (PII-free)
        $msgRes = $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", [
            'client_id' => 'rt-msg-1',
            'type' => 'text',
            'body' => 'Assalamu alaikum',
        ], 'rt-m-1')->assertCreated();

        $msgId = (int) $msgRes->json('data.id');
        $this->assertSame(1, (int) $msgRes->json('data.seq'));

        $outbox = OutboxMessage::query()
            ->where('event_type', 'chat.message_created')
            ->where('aggregate_id', (string) $msgId)
            ->firstOrFail();

        $payload = $outbox->payload;
        $this->assertSame(ChatSocketEventContract::NAMESPACE, $payload['namespace'] ?? null);
        $this->assertSame(ChatSocketEventContract::SERVER_MESSAGE, $payload['event'] ?? null);
        $this->assertSame('rt-msg-1', $payload['client_id'] ?? null);
        $this->assertSame(1, $payload['seq'] ?? null);
        $this->assertNotEmpty($payload['sent_at'] ?? null);
        $this->assertArrayNotHasKey('body', $payload);
        $serialized = (string) json_encode($payload);
        $this->assertStringNotContainsString('secret-learner@example.invalid', $serialized);
        $this->assertStringNotContainsString('secret-teacher@example.invalid', $serialized);

        // Duplicate client_id with same body replays idempotently; different body -> 409 conflict
        $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", [
            'client_id' => 'rt-msg-1',
            'type' => 'text',
            'body' => 'Assalamu alaikum',
        ], 'rt-m-1-dup')->assertOk()->assertJsonPath('data.id', $msgId);

        $this->api($learner, 'POST', "/api/v1/conversations/{$convId}/messages", [
            'client_id' => 'rt-msg-1',
            'type' => 'text',
            'body' => 'Tampered payload',
        ], 'rt-m-1-conflict')->assertStatus(409);

        // Monotonic read cursor clamps forward and ignores backwards regression
        $this->api($teacher, 'PATCH', "/api/v1/conversations/{$convId}/preferences", ['last_read_seq' => 99])
            ->assertOk()->assertJsonPath('data.last_read_seq', 1);
        $this->api($teacher, 'PATCH', "/api/v1/conversations/{$convId}/preferences", ['last_read_seq' => 0])
            ->assertOk()->assertJsonPath('data.last_read_seq', 1);

        // Confidential moderation report is not disclosed to the reported sender
        $this->api($teacher, 'POST', "/api/v1/messages/{$msgId}/report", ['reason' => 'spam', 'detail' => 'test'])
            ->assertCreated();
        $listForSender = $this->api($learner, 'GET', "/api/v1/conversations/{$convId}/messages")->assertOk();
        $this->assertStringNotContainsString('"report', (string) $listForSender->getContent());
    }
}
