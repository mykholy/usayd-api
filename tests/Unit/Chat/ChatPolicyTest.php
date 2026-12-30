<?php

declare(strict_types=1);

namespace Tests\Unit\Chat;

use App\Modules\Chat\Domain\ChatPolicy;
use App\Modules\Chat\Domain\ConversationStatus;
use App\Modules\Chat\Domain\MessageType;
use App\Modules\Chat\Domain\ReportReason;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ChatPolicyTest extends TestCase
{
    public function test_feature_and_minor_gates_fail_closed(): void
    {
        try {
            ChatPolicy::assertEnabled(false);
            $this->fail('Expected chat_disabled');
        } catch (DomainException $e) {
            $this->assertSame('chat_disabled', $e->getMessage());
        }

        ChatPolicy::assertEnabled(true);
        ChatPolicy::assertAdultRole('learner', false);
        ChatPolicy::assertAdultRole('teacher', false);

        try {
            ChatPolicy::assertAdultRole('minor', false);
            $this->fail('Expected chat_minors_disabled');
        } catch (DomainException $e) {
            $this->assertSame('chat_minors_disabled', $e->getMessage());
        }
    }

    public function test_assignment_and_send_status_guards(): void
    {
        ChatPolicy::assertAssignmentParticipant(10, 10, 20);
        ChatPolicy::assertAssignmentParticipant(20, 10, 20);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('chat_access_denied');
        ChatPolicy::assertAssignmentParticipant(99, 10, 20);
    }

    public function test_inactive_assignment_and_read_only_conversation_rejected(): void
    {
        try {
            ChatPolicy::assertAssignmentActive('cancelled');
            $this->fail('Expected inactive rejection');
        } catch (DomainException $e) {
            $this->assertSame('chat_assignment_inactive', $e->getMessage());
        }

        try {
            ChatPolicy::assertCanSend(ConversationStatus::ReadOnly);
            $this->fail('Expected read_only rejection');
        } catch (DomainException $e) {
            $this->assertSame('chat_conversation_read_only', $e->getMessage());
        }
    }

    public function test_message_type_and_payload_validation(): void
    {
        $this->assertSame(MessageType::Text, ChatPolicy::validateClientMessage('text', 'Salaam', [], 2000));
        $this->assertSame(MessageType::AyahRef, ChatPolicy::validateClientMessage('ayah_ref', null, ['surah' => 1, 'from_ayah' => 1, 'to_ayah' => 7], 2000));
        $this->assertSame(MessageType::Recitation, ChatPolicy::validateClientMessage('recitation', null, ['submission_id' => 5, 'surah' => 2, 'from_ayah' => 1, 'to_ayah' => 5], 2000));
        $this->assertSame(MessageType::Homework, ChatPolicy::validateClientMessage('homework', 'Due Friday', ['task_id' => 12], 2000));
        $this->assertSame(MessageType::LessonSummary, ChatPolicy::validateClientMessage('lesson_summary', null, ['report_id' => 3, 'lesson_id' => 8], 2000));

        // Forged system message forbidden
        try {
            ChatPolicy::validateClientMessage('system', 'fake', [], 2000);
            $this->fail('Expected system rejection');
        } catch (DomainException $e) {
            $this->assertSame('chat_message_type_forbidden', $e->getMessage());
        }

        // Unsupported media types rejected
        foreach (['voice', 'image', 'video', 'file'] as $media) {
            try {
                ChatPolicy::validateClientMessage($media, null, [], 2000);
                $this->fail("Expected {$media} rejection");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('chat_media_disabled', $e->getMessage());
            }
        }

        // Invalid ayah range rejected
        try {
            ChatPolicy::validateClientMessage('ayah_ref', null, ['surah' => 115, 'from_ayah' => 1, 'to_ayah' => 3], 2000);
            $this->fail('Expected surah bounds rejection');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('chat_invalid_ayah_ref', $e->getMessage());
        }

        // Blank text body rejected
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('chat_invalid_message_body');
        ChatPolicy::validateClientMessage('text', '   ', [], 2000);
    }

    public function test_monotonic_read_cursor_and_reply_boundaries(): void
    {
        $this->assertSame(5, ChatPolicy::clampReadCursor(5, 2, 10));
        $this->assertSame(10, ChatPolicy::clampReadCursor(5, 99, 10));
        $this->assertSame(7, ChatPolicy::clampReadCursor(5, 7, 10));

        ChatPolicy::assertSameConversationReply(4, 4);
        $this->assertContains('safeguarding', ReportReason::values());

        try {
            ChatPolicy::assertNoCursorConflict(10, 5);
            $this->fail('Expected cursor conflict');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('chat_mutually_exclusive_cursors', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('chat_invalid_reply_target');
        ChatPolicy::assertSameConversationReply(4, 9);
    }
}
