<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Chat\Domain\ConversationStatus;
use App\Modules\Chat\Infrastructure\Models\Conversation;
use App\Modules\Chat\Infrastructure\Services\ChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ChatSchemaAndServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $slotOffset = 0;

    private function seedBooking(User $learner, User $teacher, string $status = 'confirmed'): Booking
    {
        $starts = now()->utc()->addDay()->startOfHour()->addHours($this->slotOffset++);
        $ends = $starts->copy()->addMinutes(45);
        $slot = AvailabilitySlot::query()->create([
            'teacher_id' => $teacher->id,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'status' => 'booked',
        ]);

        return Booking::query()->create([
            'learner_id' => $learner->id,
            'teacher_id' => $teacher->id,
            'slot_id' => $slot->id,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'status' => $status,
        ]);
    }

    public function test_chat_migration_rollback_and_rerun_cleanly(): void
    {
        $path = 'database/migrations/2026_12_30_000040_create_educational_chat_tables.php';
        Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
        $this->assertFalse(Schema::hasTable('chat_message_reports') || Schema::hasTable('chat_messages') || Schema::hasTable('conversation_participants') || Schema::hasTable('conversations'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('conversations') && Schema::hasTable('conversation_participants') && Schema::hasTable('chat_messages') && Schema::hasTable('chat_message_reports'));
    }

    public function test_end_to_end_chat_service_invariants_zero_pii_and_rbac(): void
    {
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active', 'name' => 'Adult Learner', 'email' => 'secret-learner@example.invalid', 'phone' => '+201000000001']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'name' => 'Sheikh Teacher', 'email' => 'secret-teacher@example.invalid', 'phone' => '+201000000002']);
        $outsider = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $minor = User::factory()->create(['role' => 'minor', 'status' => 'active']);

        $booking = $this->seedBooking($learner, $teacher, 'confirmed');
        $cancelledBooking = $this->seedBooking($learner, $teacher, 'cancelled');
        $service = $this->app->make(ChatService::class);

        // Disabled by default -> 403
        config(['chat.enabled' => false]);
        try {
            $service->provisionConversation($learner, $booking->id);
            $this->fail('Expected chat_disabled 403');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatus());
        }

        config(['chat.enabled' => true, 'chat.minors_enabled' => false]);

        // Minor fail-closed -> 403
        try {
            $service->provisionConversation($minor, $booking->id);
            $this->fail('Expected minors 403');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatus());
        }

        // Outsider cannot provision -> 403
        try {
            $service->provisionConversation($outsider, $booking->id);
            $this->fail('Expected outsider 403');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatus());
        }

        // Cancelled assignment cannot provision -> 409
        try {
            $service->provisionConversation($learner, $cancelledBooking->id);
            $this->fail('Expected cancelled 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
        }

        // Idempotent provisioning creates exactly 1 conversation and exposes zero email/phone
        $first = $service->provisionConversation($learner, $booking->id);
        $second = $service->provisionConversation($teacher, $booking->id);
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['conversation']['id'], $second['conversation']['id']);
        $encoded = json_encode($first['conversation'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-learner@example.invalid', $encoded);
        $this->assertStringNotContainsString('secret-teacher@example.invalid', $encoded);
        $this->assertStringNotContainsString('+201000000001', $encoded);
        $this->assertStringNotContainsString('+201000000002', $encoded);

        $convId = $first['conversation']['id'];

        // Sequential sends, idempotent client_id replay, and 409 content conflict
        $m1 = $service->sendMessage($learner, $convId, 'cid-1', 'text', 'Assalamu alaikum');
        $this->assertFalse($m1['replayed']);
        $this->assertSame(1, $m1['message']['seq']);

        $replay = $service->sendMessage($learner, $convId, 'cid-1', 'text', 'Assalamu alaikum');
        $this->assertTrue($replay['replayed']);
        $this->assertSame($m1['message']['id'], $replay['message']['id']);

        try {
            $service->sendMessage($learner, $convId, 'cid-1', 'text', 'Different body');
            $this->fail('Expected client_id 409 conflict');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
        }

        $m2 = $service->sendMessage($teacher, $convId, 'cid-2', 'ayah_ref', 'Review Fatiha', ['surah' => 1, 'from_ayah' => 1, 'to_ayah' => 7], $m1['message']['id']);
        $this->assertSame(2, $m2['message']['seq']);

        // Cross-conversation reply rejected
        $otherBooking = $this->seedBooking($outsider, $teacher, 'confirmed');
        $otherConv = $service->provisionConversation($outsider, $otherBooking->id);
        try {
            $service->sendMessage($outsider, $otherConv['conversation']['id'], 'cid-cross', 'text', 'Hi', [], $m1['message']['id']);
            $this->fail('Expected cross-conversation reply 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getStatus());
        }

        // Cursor pagination & unread count & monotonic read cursor
        $after = $service->listMessages($learner, $convId, afterSeq: 1, limit: 10);
        $this->assertCount(1, $after['data']);
        $this->assertSame(2, $after['data'][0]['seq']);

        $updated = $service->updatePreferences($learner, $convId, ['pinned' => true, 'last_read_seq' => 99]);
        $this->assertTrue($updated['pinned']);
        $this->assertSame(2, $updated['last_read_seq']);
        $this->assertSame(0, $updated['unread_count']);

        $noRegress = $service->updatePreferences($learner, $convId, ['last_read_seq' => 1]);
        $this->assertSame(2, $noRegress['last_read_seq']);

        // List filter pinned & search
        $pinned = $service->listConversations($learner, filter: 'pinned', search: 'Sheikh');
        $this->assertCount(1, $pinned['data']);

        // Report message once + duplicate conflict + zero outsider access
        $report = $service->reportMessage($learner, $m2['message']['id'], 'safeguarding', 'Review please');
        $this->assertSame('open', $report['status']);

        try {
            $service->reportMessage($learner, $m2['message']['id'], 'spam');
            $this->fail('Expected duplicate report 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
        }

        // Read-only conversation blocks sends
        Conversation::query()->whereKey($convId)->update(['status' => ConversationStatus::ReadOnly->value]);
        try {
            $service->sendMessage($learner, $convId, 'cid-ro', 'text', 'Blocked');
            $this->fail('Expected read_only 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
        }

        // Audit & outbox persisted atomically
        $this->assertTrue(AuditEvent::query()->where('action', 'chat.conversation_provisioned')->exists());
        $this->assertTrue(AuditEvent::query()->where('action', 'chat.message_reported')->exists());
        $this->assertTrue(OutboxMessage::query()->where('event_type', 'chat.message_created')->exists());
        $this->assertTrue(OutboxMessage::query()->where('event_type', 'chat.message_reported')->exists());
    }
}
