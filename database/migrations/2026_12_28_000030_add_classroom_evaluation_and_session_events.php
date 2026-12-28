<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('lesson_reports', 'evaluation_json')) {
            Schema::table('lesson_reports', function (Blueprint $table) {
                $table->json('evaluation_json')->nullable()->after('attendance_status');
            });
        }

        if (! Schema::hasTable('lesson_session_events')) {
            Schema::create('lesson_session_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 24);
                $table->string('event_type', 32)->index();
                $table->string('provider', 32)->default('livekit');
                $table->timestamp('occurred_at');
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['booking_id', 'occurred_at']);
                $table->index(['booking_id', 'user_id', 'event_type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_session_events');

        if (Schema::hasColumn('lesson_reports', 'evaluation_json')) {
            Schema::table('lesson_reports', function (Blueprint $table) {
                $table->dropColumn('evaluation_json');
            });
        }
    }
};
