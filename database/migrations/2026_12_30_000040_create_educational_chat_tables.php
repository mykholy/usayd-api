<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained('bookings')->restrictOnDelete();
            $table->foreignId('learner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24)->default('active')->index();
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->timestamps();

            $table->unique('assignment_id');
            $table->index(['learner_id', 'updated_at']);
            $table->index(['teacher_id', 'updated_at']);
        });

        Schema::create('conversation_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 24);
            $table->unsignedBigInteger('last_read_seq')->default(0);
            $table->unsignedBigInteger('last_delivered_seq')->default(0);
            $table->timestamp('muted_until')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->unsignedBigInteger('hidden_before_seq')->default(0);
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'pinned_at']);
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('client_id', 128)->nullable();
            $table->string('source_event_id', 128)->nullable();
            $table->unsignedBigInteger('seq');
            $table->string('type', 32);
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('reply_to_id')->nullable()->constrained('chat_messages')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'seq']);
            $table->unique(['conversation_id', 'sender_id', 'client_id']);
            $table->unique(['conversation_id', 'source_event_id']);
            $table->index(['conversation_id', 'created_at']);
        });

        Schema::create('chat_message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('chat_messages')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 48);
            $table->string('detail', 1000)->nullable();
            $table->string('status', 24)->default('open')->index();
            $table->string('case_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['message_id', 'reporter_id']);
            $table->index(['conversation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_message_reports');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('conversation_participants');
        Schema::dropIfExists('conversations');
    }
};
