<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('bookings', 'active_slot_id')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement(
                "ALTER TABLE bookings ADD COLUMN active_slot_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status <> 'cancelled' THEN slot_id ELSE NULL END) STORED NULL"
            );
            DB::statement('ALTER TABLE bookings ADD UNIQUE INDEX bookings_active_slot_id_unique (active_slot_id)');

            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedBigInteger('active_slot_id')
                ->nullable()
                ->storedAs("CASE WHEN status <> 'cancelled' THEN slot_id ELSE NULL END");
            $table->unique('active_slot_id', 'bookings_active_slot_id_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('bookings', 'active_slot_id')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropUnique('bookings_active_slot_id_unique');
            $table->dropColumn('active_slot_id');
        });
    }
};
