<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('programs', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 128)->unique();
            $table->string('title_ar', 200);
            $table->string('title_en', 200);
            $table->string('summary_ar', 500);
            $table->string('summary_en', 500);
            $table->text('description_ar');
            $table->text('description_en');
            $table->string('level', 64)->index();
            $table->string('audience', 32)->default('adult');
            $table->unsignedSmallInteger('duration_minutes');
            $table->boolean('is_published')->default(false)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_published', 'sort_order', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('programs');
    }
};
