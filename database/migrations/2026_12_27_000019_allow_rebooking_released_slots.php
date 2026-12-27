<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // Keep a regular index for the foreign key before dropping uniqueness so cancelled slots can be re-booked.
            $table->index('slot_id', 'bookings_slot_id_index');
            $table->dropUnique('bookings_slot_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unique('slot_id', 'bookings_slot_id_unique');
            $table->dropIndex('bookings_slot_id_index');
        });
    }
};
